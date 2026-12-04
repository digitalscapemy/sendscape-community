<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Services\DeliveryHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * The last 24 hours per sending host, for the superadmin Overview card.
 * Same scan() as platform:delivery-health, cached five minutes: it is a
 * platform-wide group-by and the card is on the operator's landing page.
 */
class DeliveryHealthController extends Controller
{
    public function index(DeliveryHealth $health): JsonResponse
    {
        $data = Cache::remember('superadmin:delivery-health', 300, function () use ($health) {
            $to = now();
            $from = $to->copy()->subDay();
            $rows = $health->scan($from, $to);

            return [
                'window' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()],
                'rows' => $rows,
                'alerting' => array_column($health->alerts($rows), 'host'),
            ];
        });

        return response()->json(['data' => $data]);
    }
}
