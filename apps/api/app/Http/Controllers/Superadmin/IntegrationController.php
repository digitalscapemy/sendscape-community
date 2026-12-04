<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\AnthropicConfig;
use App\Services\AutomationEngine;
use App\Services\AutomationSwitch;
use App\Services\GithubAuthConfig;
use App\Services\GoogleAuthConfig;
use App\Services\InboundStorage;
use App\Services\R2Config;
use App\Services\S3Config;
use App\Services\SecurityLog;
use App\Services\SocialAuthConfig;
use App\Support\Integrations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Superadmin > Integrations. Core's own entries are handled here; an edition
 * package adds more through the Integrations registry (Cloud: billing
 * providers, the affiliate program, ad pixels).
 */
class IntegrationController extends Controller
{
    /** Core integrations this endpoint may configure. */
    protected const CORE = ['google', 'github', 's3', 'r2', 'automations', 'anthropic'];

    public function __construct(protected Integrations $extra) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->statuses()]);
    }

    public function update(Request $request, string $integration, GoogleAuthConfig $google, GithubAuthConfig $github, S3Config $s3, R2Config $r2, InboundStorage $storage): JsonResponse
    {
        if (in_array($integration, self::CORE, true)) {
            match ($integration) {
                'google' => $this->updateSocial($request, $google, 'Google'),
                'github' => $this->updateSocial($request, $github, 'GitHub'),
                's3' => $this->updateS3($request, $s3, $storage),
                'r2' => $this->updateR2($request, $r2, $storage),
                'automations' => $this->updateAutomations($request),
                'anthropic' => $this->updateAnthropic($request, app(AnthropicConfig::class)),
            };
        } else {
            abort_unless($this->extra->has($integration), 404);
            $this->extra->update($integration, $request);
        }

        return response()->json(['data' => $this->statuses()]);
    }

    /** @return array<string, array> */
    protected function statuses(): array
    {
        return [
            'google' => app(GoogleAuthConfig::class)->status(),
            'github' => app(GithubAuthConfig::class)->status(),
            's3' => app(S3Config::class)->status(),
            'r2' => app(R2Config::class)->status(),
            'automations' => app(AutomationSwitch::class)->status(),
            'anthropic' => app(AnthropicConfig::class)->status(),
        ] + $this->extra->statuses();
    }

    /**
     * Platform-wide automation pause (see AutomationSwitch). Resuming
     * redispatches every run that was held, so nothing waits for the
     * 15-minute stuck-run sweep.
     */
    protected function updateAutomations(Request $request): void
    {
        $data = $request->validate(['paused' => ['required', 'boolean']]);
        $switch = app(AutomationSwitch::class);

        if ($switch->paused() === $data['paused']) {
            return;
        }

        $switch->set($data['paused']);
        $redispatched = $data['paused'] ? 0 : app(AutomationEngine::class)->reap(0, PHP_INT_MAX);

        app(SecurityLog::class)->record('admin.integration_updated', null, [
            'integration' => 'automations',
            'paused' => $data['paused'],
            'redispatched' => $redispatched,
        ]);
    }

    /**
     * A social sign-in provider (Google, GitHub): client id, write-only
     * secret, optional redirect override and the enable toggle.
     */
    protected function updateSocial(Request $request, SocialAuthConfig $social, string $label): void
    {
        $key = $social->key();

        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'client_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'client_secret' => ['sometimes', 'nullable', 'string', 'max:255'],
            'redirect_uri' => ['sometimes', 'nullable', 'url', 'max:255'],
        ]);

        // DB settings override env but cannot blank an env-provided value -
        // null deletes the row so resolution falls back to env, then derived.
        // The secret is only ever written when the field is present; the UI
        // omits it to keep the stored one.
        foreach (['client_id', 'client_secret', 'redirect_uri'] as $field) {
            if (array_key_exists($field, $data)) {
                Setting::set("{$key}.{$field}", $data[$field]);
            }
        }

        if (array_key_exists('enabled', $data)) {
            if ($data['enabled'] && ! ($social->clientId() && $social->clientSecret())) {
                throw ValidationException::withMessages([
                    'enabled' => "Add a client ID and secret before enabling {$label} sign-in.",
                ]);
            }

            Setting::set("{$key}.enabled", $data['enabled'] ? '1' : '0');
        }
    }

    /**
     * Amazon S3, where SES writes received mail and where it is stored. The
     * keys are optional (blank = the AWS keys SES sends with) and write-only.
     * Every save with a bucket proves access with a write and delete of a tiny
     * object under inbound/ - a wrong bucket or key found here is a 422,
     * found later it is lost mail.
     */
    protected function updateS3(Request $request, S3Config $s3, InboundStorage $storage): void
    {
        $data = $request->validate([
            'bucket' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/'],
            'topic_arn' => ['sometimes', 'nullable', 'string', 'max:256', 'regex:/^arn:aws:sns:[a-z0-9-]+:\d{12}:[A-Za-z0-9_-]{1,256}$/'],
            'access_key_id' => ['sometimes', 'nullable', 'string', 'max:128'],
            'secret_access_key' => ['sometimes', 'nullable', 'string', 'max:256'],
            // Drop the saved keys and go back to the SES ones.
            'clear_keys' => ['sometimes', 'boolean'],
        ], [
            'bucket.regex' => 'Bucket names are 3-63 lowercase letters, digits, dots and hyphens.',
            'topic_arn.regex' => 'That does not look like an SNS topic ARN (arn:aws:sns:us-east-1:123456789012:sendscape-inbound).',
        ]);

        $keys = ['bucket', 'topic_arn', 'access_key_id', 'secret_access_key'];
        $before = array_combine($keys, array_map(fn ($k) => Setting::get("s3.{$k}"), $keys));

        foreach ($keys as $key) {
            if (array_key_exists($key, $data)) {
                Setting::set("s3.{$key}", $data[$key]);
            }
        }

        if ($data['clear_keys'] ?? false) {
            Setting::set('s3.access_key_id', null);
            Setting::set('s3.secret_access_key', null);
        }

        if (Setting::get('s3.access_key_id') xor Setting::get('s3.secret_access_key')) {
            $this->restoreSettings('s3', $before);

            throw ValidationException::withMessages(['access_key_id' => 'Enter both the access key ID and the secret, or leave both blank to use the SES keys.']);
        }

        if ($s3->bucket()) {
            try {
                $disk = $storage->landing();
                $disk->put('inbound/sendscape-connection-check', 'ok');
                $disk->delete('inbound/sendscape-connection-check');
            } catch (\Throwable $e) {
                $this->restoreSettings('s3', $before);

                throw ValidationException::withMessages(['bucket' => 'Could not write to the bucket: '.mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        app(SecurityLog::class)->record('admin.integration_updated', null, ['integration' => 's3']);
    }

    /** Put settings back after a failed check, so a bad save changes nothing. */
    protected function restoreSettings(string $prefix, array $values): void
    {
        foreach ($values as $key => $value) {
            Setting::set("{$prefix}.{$key}", $value);
        }
    }

    /**
     * Cloudflare R2, the archive for received mail. The secret is
     * write-only. Enabling it proves the credentials first with a write and
     * delete of a tiny object - a wrong key found here is a 422, found later
     * it would silently leave every message on the S3 landing bucket.
     */
    protected function updateR2(Request $request, R2Config $r2, InboundStorage $storage): void
    {
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'account_id' => ['sometimes', 'nullable', 'string', 'regex:/^[a-f0-9]{32}$/i'],
            'access_key_id' => ['sometimes', 'nullable', 'string', 'max:128'],
            'secret_access_key' => ['sometimes', 'nullable', 'string', 'max:256'],
            'bucket' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/'],
        ], [
            'account_id.regex' => 'The account ID is the 32-character hex id shown in the Cloudflare dashboard (R2 > Overview).',
            'bucket.regex' => 'Bucket names are 3-63 lowercase letters, digits and hyphens.',
        ]);

        foreach (['account_id', 'access_key_id', 'secret_access_key', 'bucket'] as $key) {
            if (array_key_exists($key, $data)) {
                Setting::set("r2.{$key}", $data[$key]);
            }
        }

        // Re-checked on every save while it is on, so a bad key change is refused too.
        $wantsOn = $data['enabled'] ?? (Setting::get('r2.enabled') === '1');

        if ($wantsOn) {
            if (! $r2->configured()) {
                throw ValidationException::withMessages(['enabled' => 'Fill in the account ID, access key, secret and bucket first.']);
            }

            try {
                $disk = $storage->r2();
                $disk->put('sendscape-connection-check', 'ok');
                $disk->delete('sendscape-connection-check');
            } catch (\Throwable $e) {
                throw ValidationException::withMessages(['enabled' => 'Could not write to the bucket: '.mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        if (array_key_exists('enabled', $data)) {
            Setting::set('r2.enabled', $data['enabled'] ? '1' : '0');
        }

        app(SecurityLog::class)->record('admin.integration_updated', null, ['integration' => 'r2']);
    }

    /**
     * Claude for "Build with AI" in the automation editor: write-only API
     * key, optional model override, enable toggle.
     */
    protected function updateAnthropic(Request $request, AnthropicConfig $anthropic): void
    {
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'api_key' => ['sometimes', 'nullable', 'string', 'max:255'],
            'model' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[a-z0-9.\-]+$/'],
        ]);

        foreach (['api_key', 'model'] as $key) {
            if (array_key_exists($key, $data)) {
                Setting::set("anthropic.{$key}", $data[$key]);
            }
        }

        if (array_key_exists('enabled', $data)) {
            if ($data['enabled'] && ! $anthropic->apiKey()) {
                throw ValidationException::withMessages(['enabled' => 'Add an API key before enabling AI.']);
            }
            Setting::set('anthropic.enabled', $data['enabled'] ? '1' : '0');
        }

        app(SecurityLog::class)->record('admin.integration_updated', null, ['integration' => 'anthropic']);
    }
}
