<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PerPage;
use App\Models\Suppression;
use App\Services\SuppressionService;
use App\Services\WebhookDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SuppressionController extends Controller
{
    use PerPage;

    public function index(Request $request): JsonResponse
    {
        $items = $request->account()->suppressions()
            ->when($request->filled('search'), fn ($q) => $q->where('address', 'like', '%'.$request->string('search').'%'))
            ->latest()
            ->paginate($this->perPage($request, 50));

        return response()->json($items);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'address' => ['required', 'email'],
        ]);

        $item = $request->account()->suppressions()->updateOrCreate(
            ['address' => strtolower($data['address'])],
            ['reason' => 'manual'],
        );

        if ($item->wasRecentlyCreated) {
            app(WebhookDispatcher::class)->emit('suppression.created', $request->account(), $item->presentPublic(), "suppression.created:{$item->id}");
        }

        return response()->json(['data' => $item], 201);
    }

    /**
     * POST /suppressions/import - up to 500 addresses, all marked manual.
     * Partial-import semantics like ContactController::import: invalid rows
     * and duplicates are counted, never a whole-request failure.
     */
    public function import(Request $request): JsonResponse
    {
        $account = $request->account();

        $data = $request->validate([
            'addresses' => ['required', 'array', 'max:500'],
            'addresses.*' => ['required', 'string', 'max:255'],
        ]);

        $invalid = 0;
        $rows = [];
        foreach ($data['addresses'] as $raw) {
            $email = strtolower(trim($raw));
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $invalid++;

                continue;
            }
            $rows[$email] = true; // payload-internal dupes collapse silently
        }

        $existing = $account->suppressions()->whereIn('address', array_keys($rows))->pluck('address')->all();
        $fresh = array_keys(array_diff_key($rows, array_flip($existing)));

        if ($fresh !== []) {
            $now = now();
            // One statement, and Postgres-safe against unique(user_id, address)
            // under a concurrent import.
            Suppression::query()->insertOrIgnore(array_map(fn (string $address) => [
                'user_id' => $account->id,
                'address' => $address,
                'reason' => 'manual',
                'detail' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ], $fresh));

            foreach ($account->suppressions()->whereIn('address', $fresh)->get() as $item) {
                app(WebhookDispatcher::class)->emit('suppression.created', $account, $item->presentPublic(), "suppression.created:{$item->id}");
            }
        }

        return response()->json(['data' => [
            'imported' => count($fresh),
            'duplicates' => count($existing),
            'invalid' => $invalid,
        ]]);
    }

    /** GET /suppressions/export.csv - the whole list, newest first. */
    public function export(Request $request): StreamedResponse
    {
        $query = $request->account()->suppressions();

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['address', 'reason', 'detail', 'created_at']);
            foreach ($query->lazyByIdDesc(1000) as $s) {
                fputcsv($out, array_map([SendLogController::class, 'csvSafe'], [
                    $s->address, $s->reason, $s->detail, $s->created_at?->toIso8601String(),
                ]));
            }
            fclose($out);
        }, 'suppressions-'.now()->format('Ymd-Hi').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function destroy(Request $request, Suppression $suppression): JsonResponse
    {
        abort_unless($suppression->user_id === $request->account()->id, 404);

        // Payload built before the delete - the row is gone afterwards.
        $payload = $suppression->presentPublic();
        $id = $suppression->id;
        $suppression->delete();

        // Otherwise SES keeps refusing the address on our behalf on this
        // account's own tenant list. The shared account list is never
        // touched from here (see unsuppressEverywhere).
        app(SuppressionService::class)->unsuppressEverywhere($request->account(), $payload['address']);

        app(WebhookDispatcher::class)->emit('suppression.deleted', $request->account(), $payload, "suppression.deleted:{$id}");

        return response()->json(['data' => true]);
    }
}
