<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PerPage;
use App\Models\Contact;
use App\Models\ContactUnsubscribe;
use App\Rules\PropertyMap;
use App\Services\AutomationEngine;
use App\Services\EventIngress;
use App\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ContactController extends Controller
{
    use PerPage;

    public function index(Request $request): JsonResponse
    {
        $contacts = $request->account()->contacts()
            ->with('groups')
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%'.$request->string('search').'%';
                $q->where(fn ($w) => $w
                    ->where('email', 'like', $term)
                    ->orWhere('first_name', 'like', $term)
                    ->orWhere('last_name', 'like', $term));
            })
            ->when($request->filled('group_id'), fn ($q) => $q
                ->whereHas('groups', fn ($g) => $g->where('contact_groups.id', $request->integer('group_id'))))
            ->when($request->input('status') === 'subscribed', fn ($q) => $q->whereNull('unsubscribed_at'))
            ->when($request->input('status') === 'unsubscribed', fn ($q) => $q->whereNotNull('unsubscribed_at'))
            ->latest()->latest('id')
            ->paginate($this->perPage($request, 15))
            ->through(fn ($c) => $c->present());

        return response()->json($contacts);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->account();

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'properties' => ['nullable', new PropertyMap],
            'group_ids' => ['nullable', 'array'],
            'group_ids.*' => ['integer'],
        ]);

        if ($user->contacts()->count() >= $user->contact_limit) {
            return response()->json([
                'message' => "You've reached your contact limit ({$user->contact_limit}). Upgrade your marketing plan to add more contacts.",
            ], 422);
        }

        $email = Contact::normalizeEmail($data['email']);
        if ($user->contacts()->where('email', $email)->exists()) {
            return response()->json(['message' => 'This contact already exists.'], 422);
        }

        $contact = $user->contacts()->create([
            'email' => $email,
            'first_name' => $data['first_name'] ?? null,
            'last_name' => $data['last_name'] ?? null,
            'properties' => PropertyMap::sanitize($data['properties'] ?? null),
        ]);

        // Re-adding someone who opted out before their row was deleted: the
        // opt-out comes back with them.
        if ($optedOut = ContactUnsubscribe::forEmails($user->id, [$email])[$email] ?? null) {
            $contact->forceFill(['unsubscribed_at' => $optedOut])->save();
        }

        $contact->groups()->sync($this->ownedGroupIds($request, $data['group_ids'] ?? []));

        app(EventIngress::class)->emitBuiltIn($user, 'sendscape:contact.created', $contact, ['email' => $contact->email, 'source' => 'dashboard']);

        return response()->json(['data' => $contact->load('groups')->present()], 201);
    }

    /**
     * Bulk import (client-parsed CSV arrives as JSON rows). Partial by design:
     * invalid rows, duplicates, and rows beyond the contact cap are skipped
     * and counted, never a whole-request failure.
     */
    public function import(Request $request): JsonResponse
    {
        $user = $request->account();
        $max = config('marketing.import_max_rows', 500);

        $data = $request->validate([
            'contacts' => ['required', 'array', "max:{$max}"],
            'contacts.*.email' => ['required', 'string', 'max:255'],
            'contacts.*.first_name' => ['nullable', 'string', 'max:100'],
            'contacts.*.last_name' => ['nullable', 'string', 'max:100'],
            // Lenient on purpose (partial-import semantics): rowForInsert
            // sanitises the map, dropping what does not fit rather than
            // failing the chunk over one odd CSV cell.
            'contacts.*.properties' => ['nullable', 'array'],
            'group_ids' => ['nullable', 'array'],
            'group_ids.*' => ['integer'],
        ]);

        // Normalize + validate + dedupe within the payload first, so the
        // headroom slice below only spends the cap on rows that can land.
        $invalid = 0;
        $rows = [];
        foreach ($data['contacts'] as $row) {
            $email = Contact::normalizeEmail($row['email']);
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $invalid++;

                continue;
            }
            $rows[$email] ??= $row; // payload-internal dupes collapse silently
        }

        $existing = $user->contacts()
            ->whereIn('email', array_keys($rows))
            ->pluck('email')->all();
        $fresh = array_diff_key($rows, array_flip($existing));

        $headroom = max(0, $user->contact_limit - $user->contacts()->count());
        $toInsert = array_slice($fresh, 0, $headroom, preserve_keys: true);
        $overLimit = count($fresh) - count($toInsert);

        $now = now();
        // An address that opted out and was later deleted stays opted out
        // when the same list is imported again.
        $optedOut = ContactUnsubscribe::forEmails($user->id, array_map('strval', array_keys($toInsert)));
        // insertOrIgnore bypasses model events, so rowForInsert supplies the
        // normalized email + unsubscribe token the creating hook would set.
        Contact::query()->insertOrIgnore(
            array_map(function ($row) use ($user, $now, $optedOut) {
                $insert = Contact::rowForInsert($user->id, $row, $now);

                return $insert + ['unsubscribed_at' => $optedOut[$insert['email']] ?? null];
            }, array_values($toInsert)),
        );

        // Group attach applies to every submitted address that exists now -
        // imported AND pre-existing duplicates (importing "FB Leads.csv" into
        // the FB Leads group should tag the ones you already had).
        $groupIds = $this->ownedGroupIds($request, $data['group_ids'] ?? []);
        if ($groupIds !== []) {
            $user->contacts()->whereIn('email', array_keys($rows))->pluck('id')
                ->chunk(500)
                ->each(function ($ids) use ($groupIds) {
                    $pivot = [];
                    foreach ($ids as $contactId) {
                        foreach ($groupIds as $groupId) {
                            $pivot[] = ['contact_id' => $contactId, 'contact_group_id' => $groupId];
                        }
                    }
                    DB::table('contact_group_members')->insertOrIgnore($pivot);
                });
        }

        // Bulk inserts fire no model events, so the built-in trigger is
        // emitted here for exactly the rows this request created.
        $ingress = app(EventIngress::class);
        if ($toInsert !== [] && app(AutomationEngine::class)->hasListeners($user, 'sendscape:contact.created')) {
            $user->contacts()->whereIn('email', array_map('strval', array_keys($toInsert)))->where('created_at', $now)->get()
                ->each(fn (Contact $c) => $ingress->emitBuiltIn($user, 'sendscape:contact.created', $c, ['email' => $c->email, 'source' => 'import']));
        }

        return response()->json(['data' => [
            'imported' => count($toInsert),
            'duplicates' => count($existing),
            'invalid' => $invalid,
            'skipped_over_limit' => $overLimit,
        ]]);
    }

    public function update(Request $request, Contact $contact): JsonResponse
    {
        abort_unless($contact->user_id === $request->account()->id, 404);

        $data = $request->validate([
            'first_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            // Replaces the whole map; null or {} clears it.
            'properties' => ['nullable', new PropertyMap],
            'subscribed' => ['nullable', 'boolean'],
            'group_ids' => ['nullable', 'array'],
            'group_ids.*' => ['integer'],
        ]);

        $contact->fill([
            'first_name' => $data['first_name'] ?? $contact->first_name,
            'last_name' => $data['last_name'] ?? $contact->last_name,
        ]);

        if (array_key_exists('properties', $data)) {
            $contact->properties = PropertyMap::sanitize($data['properties']);
        }

        // Resubscribe is deliberately allowed here (dashboard-only): consent
        // responsibility sits with the customer per ToS, matching Resend.
        if (array_key_exists('subscribed', $data) && $data['subscribed'] !== null) {
            $resubscribing = $data['subscribed'] && $contact->unsubscribed_at !== null;
            $contact->unsubscribed_at = $data['subscribed'] ? null : ($contact->unsubscribed_at ?? now());

            // An explicit resubscribe is the only thing that lifts a
            // remembered opt-out - and it is recorded, because it overrides
            // something the recipient asked for.
            if ($resubscribing) {
                ContactUnsubscribe::where('user_id', $contact->user_id)->where('email', $contact->email)->delete();
                app(SecurityLog::class)->record('contact.resubscribed', $request->account(), ['contact_id' => $contact->id]);
            }
        }

        $contact->save();

        if (array_key_exists('group_ids', $data)) {
            $contact->groups()->sync($this->ownedGroupIds($request, $data['group_ids'] ?? []));
        }

        return response()->json(['data' => $contact->load('groups')->present()]);
    }

    /** Distinct property keys in use - feeds the insert-tag menu and the segment builder. */
    public function propertyKeys(Request $request): JsonResponse
    {
        return response()->json(['data' => Contact::propertyKeysFor($request->account())]);
    }

    public function destroy(Request $request, Contact $contact): JsonResponse
    {
        abort_unless($contact->user_id === $request->account()->id, 404);
        ContactUnsubscribe::rememberFor($contact);
        $contact->delete();

        return response()->json(['data' => true]);
    }

    /**
     * Cross-tenant rail: silently drop any submitted group id the user does
     * not own instead of 403ing the whole request.
     */
    protected function ownedGroupIds(Request $request, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $request->account()->contactGroups()
            ->whereIn('id', $ids)
            ->pluck('id')->all();
    }
}
