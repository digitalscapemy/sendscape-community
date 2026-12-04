<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Concerns\PerPage;
use App\Http\Controllers\Controller;
use App\Models\Suppression;
use App\Services\SecurityLog;
use App\Services\SesClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The PLATFORM suppression list: rows with no owning customer (user_id null),
 * written when SES reports a bounce or complaint that matches no customer
 * send - in practice Sendscape's own mail. They gate only PlatformMailer
 * (Suppression::isPlatformSuppressed), and this is the only place they can
 * be seen or lifted. Customer lists stay on the customer's own page.
 */
class SuppressionController extends Controller
{
    use PerPage;

    public function index(Request $request): JsonResponse
    {
        $rows = Suppression::query()
            ->whereNull('user_id')
            ->when($request->filled('search'), fn ($q) => $q->where('address', 'like', '%'.mb_strtolower((string) $request->string('search')).'%'))
            ->latest()
            ->latest('id')
            ->paginate($this->perPage($request, 25));

        return response()->json($rows->through(fn (Suppression $s) => $s->presentPublic()));
    }

    public function destroy(Suppression $suppression, SesClient $ses): JsonResponse
    {
        abort_unless($suppression->user_id === null, 404);

        $address = $suppression->address;
        $suppression->delete();

        // Platform mail carries no tenant, so the entry SES holds is on the
        // account-level list. Best effort: the API is throttled (~1/s).
        $sesCleared = $ses->unsuppress($address);

        app(SecurityLog::class)->record('admin.platform_suppression_removed', null, [
            'address' => $address,
            'ses_cleared' => $sesCleared,
        ]);

        return response()->json(['data' => ['ses_cleared' => $sesCleared]]);
    }
}
