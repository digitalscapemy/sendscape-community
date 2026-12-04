<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\ContactEvent;
use App\Models\ContactUnsubscribe;
use App\Models\EventDefinition;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The one front door for "an event happened to a contact", shared by the
 * public `POST /v1/events/send`, the dashboard's test send and MCP. Shape is
 * Resend's: {event, email | contact_id, payload}.
 *
 * Built-in `sendscape:` events are emitted by the platform itself through
 * emitBuiltIn(); a customer can never send one.
 */
class EventIngress
{
    public const MAX_PAYLOAD_BYTES = 32768;

    public function __construct(protected AutomationEngine $engine) {}

    /**
     * @throws ValidationException
     */
    public function send(User $account, array $input, string $source = 'api'): ContactEvent
    {
        $event = is_string($input['event'] ?? null) ? trim($input['event']) : '';
        if ($event === '' || ! preg_match(EventDefinition::NAME_PATTERN, $event)) {
            throw ValidationException::withMessages(['event' => 'Event names are up to 120 letters, digits, ".", "_", "-" or ":".']);
        }
        if (str_starts_with($event, EventDefinition::RESERVED_PREFIX)) {
            throw ValidationException::withMessages(['event' => 'The "sendscape:" prefix is reserved for built-in events.']);
        }

        $hasEmail = isset($input['email']) && $input['email'] !== '';
        $hasId = isset($input['contact_id']) && $input['contact_id'] !== '';
        if ($hasEmail === $hasId) {
            throw ValidationException::withMessages(['email' => 'Provide either email or contact_id, not both.']);
        }

        $payload = $input['payload'] ?? [];
        if (! is_array($payload) || ($payload !== [] && array_is_list($payload))) {
            throw ValidationException::withMessages(['payload' => 'The payload must be a JSON object.']);
        }
        if (strlen((string) json_encode($payload)) > self::MAX_PAYLOAD_BYTES) {
            throw ValidationException::withMessages(['payload' => 'The payload is larger than 32 KB.']);
        }

        $definition = $account->eventDefinitions()->where('name', $event)->first();
        if ($definition?->schema) {
            $payload = $this->coerce($payload, $definition->schema);
        }

        if ($hasId) {
            $contact = $account->contacts()->find((int) $input['contact_id']);
            if (! $contact) {
                throw ValidationException::withMessages(['contact_id' => 'No contact with that id.']);
            }
        } else {
            $email = is_string($input['email']) ? Contact::normalizeEmail($input['email']) : '';
            if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
                throw ValidationException::withMessages(['email' => 'The email must be a valid email address.']);
            }
            $contact = $this->contactFor($account, $email);
        }

        return $this->engine->ingest($account, $event, $contact, $payload, $source);
    }

    /**
     * Platform events (contact created, email opened/clicked). Cheap no-op
     * when no automation listens, so hot paths can call it unconditionally.
     */
    public function emitBuiltIn(User $account, string $event, ?Contact $contact, array $payload = []): void
    {
        if (! $contact || ! $this->engine->hasListeners($account, $event)) {
            return;
        }

        try {
            $this->engine->ingest($account, $event, $contact, $payload, 'system');
        } catch (\Throwable $e) {
            // An automation must never be able to break the path that fired it.
            report($e);
        }
    }

    /**
     * Find the contact, or create it - as Resend does - when there is room
     * under the plan's contact limit. A remembered opt-out comes back with it.
     */
    protected function contactFor(User $account, string $email): Contact
    {
        $contact = $account->contacts()->where('email', $email)->first();
        if ($contact) {
            return $contact;
        }

        if ($account->contacts()->count() >= $account->contact_limit) {
            throw ValidationException::withMessages([
                'email' => "No contact with this email, and the contact limit ({$account->contact_limit}) is reached, so it cannot be created.",
            ]);
        }

        $contact = $account->contacts()->create(['email' => $email]);
        if ($optedOut = ContactUnsubscribe::forEmails($account->id, [$email])[$email] ?? null) {
            $contact->forceFill(['unsubscribed_at' => $optedOut])->save();
        }

        $this->emitBuiltIn($account, 'sendscape:contact.created', $contact, ['email' => $email, 'source' => 'event']);

        return $contact;
    }

    /**
     * Validate + coerce the payload against a flat schema. Keys not in the
     * schema pass through untouched; a key in the schema with the wrong type
     * is a 422, as in Resend.
     */
    public function coerce(array $payload, array $schema): array
    {
        $errors = [];

        foreach ($schema as $key => $type) {
            if (! array_key_exists($key, $payload) || $payload[$key] === null) {
                continue;
            }
            $v = $payload[$key];

            switch ($type) {
                case 'string':
                    if (! is_scalar($v)) {
                        $errors["payload.$key"] = "\"$key\" must be a string.";
                    } else {
                        $payload[$key] = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
                    }
                    break;
                case 'number':
                    if (! is_numeric($v) || is_bool($v)) {
                        $errors["payload.$key"] = "\"$key\" must be a number.";
                    } else {
                        $payload[$key] = $v + 0;
                    }
                    break;
                case 'boolean':
                    $b = is_bool($v) ? $v : filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    if ($b === null) {
                        $errors["payload.$key"] = "\"$key\" must be true or false.";
                    } else {
                        $payload[$key] = $b;
                    }
                    break;
                case 'date':
                    $t = is_string($v) ? strtotime($v) : false;
                    if ($t === false) {
                        $errors["payload.$key"] = "\"$key\" must be a date.";
                    } else {
                        $payload[$key] = gmdate('Y-m-d\TH:i:s\Z', $t);
                    }
                    break;
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $payload;
    }

    /**
     * Validate a schema definition: flat {key: type}, at most 50 keys.
     *
     * @throws ValidationException
     */
    public static function validateSchema(mixed $schema): ?array
    {
        if ($schema === null || $schema === []) {
            return null;
        }
        if (! is_array($schema) || array_is_list($schema) || count($schema) > 50) {
            throw ValidationException::withMessages(['schema' => 'The schema is a flat object of up to 50 {key: type} pairs.']);
        }
        foreach ($schema as $key => $type) {
            if (! is_string($key) || ! preg_match('/^[A-Za-z0-9_]{1,64}$/', $key)) {
                throw ValidationException::withMessages(['schema' => 'Schema keys are letters, digits and "_" (max 64).']);
            }
            if (! in_array($type, EventDefinition::SCHEMA_TYPES, true)) {
                throw ValidationException::withMessages(['schema' => "\"$key\" must be one of: ".implode(', ', EventDefinition::SCHEMA_TYPES).'.']);
            }
        }

        return $schema;
    }
}
