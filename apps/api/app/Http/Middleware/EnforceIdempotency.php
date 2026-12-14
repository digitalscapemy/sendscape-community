<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotency-Key on the public send endpoints (route-level, after api.key
 * and throttle:send - an unauthenticated or flood-capped request never
 * claims a key).
 *
 * Same key + same body within 24 h -> the stored response, replayed with
 * Idempotency-Replayed: true. Same key + different body -> 422. Same key
 * while the first request is still running -> 409. Only 2xx and validation
 * 422s are stored: a 429 (quota), 403 (paused) or 5xx is a verdict about a
 * moment, not about the request, and must be retryable with the same key.
 */
class EnforceIdempotency
{
    public const HEADER = 'Idempotency-Key';

    public function handle(Request $request, Closure $next): Response
    {
        $raw = trim((string) $request->header(self::HEADER));

        if ($raw === '') {
            return $next($request);
        }

        if (strlen($raw) > IdempotencyKey::MAX_KEY_LENGTH) {
            return $this->withKey(response()->json([
                'error' => 'idempotency_key_invalid',
                'message' => 'Idempotency-Key must be between 1 and '.IdempotencyKey::MAX_KEY_LENGTH.' characters.',
            ], 422), $raw);
        }

        $apiKey = $request->attributes->get('api_key');
        if (! $apiKey instanceof ApiKey) {
            // Never break sending over bookkeeping.
            Log::warning('idempotency: no api key on request');

            return $next($request);
        }

        // The customer's key is arbitrary input: hash it before it becomes a
        // column value. The body hash is over a canonical (key-sorted) JSON so
        // key order in the client's payload does not matter.
        $keyHash = hash('sha256', $raw);
        $requestHash = self::hashBody($request->isJson() ? $request->json()->all() : $request->all());

        [$verdict, $row] = IdempotencyKey::claim($apiKey, $keyHash, $requestHash);

        $response = match ($verdict) {
            'mismatch' => response()->json([
                'error' => 'idempotency_key_reused',
                'message' => 'This Idempotency-Key was already used with a different request body.',
            ], 422),
            'in_progress' => response()->json([
                'error' => 'idempotency_in_progress',
                'message' => 'A request with this Idempotency-Key is still being processed. Retry shortly.',
            ], 409),
            'replay' => response()->json($row->response_body, $row->response_status)
                ->header('Idempotency-Replayed', 'true'),
            default => $this->run($request, $next, $row),
        };

        return $this->withKey($response, $raw);
    }

    protected function run(Request $request, Closure $next, IdempotencyKey $row): Response
    {
        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            if (self::somethingWasSent($request)) {
                // A message already reached the provider: releasing the key
                // would let the client's retry send it again. Keep a verdict
                // that says so instead.
                $row->complete(500, [
                    'error' => 'internal_error',
                    'message' => 'The request failed after at least one message was sent. It will not be repeated with this Idempotency-Key; check GET /v1/emails before sending again.',
                ], $request->attributes->get('idempotency.send_log_id'));
            } else {
                $row->release();
            }

            throw $e;
        }

        $status = $response->getStatusCode();

        // A 200 that is really "nothing was sent, try later" (a batch refused
        // whole by quota or a pause) must stay retryable like the 429 it is.
        $retryable = (bool) $request->attributes->get('idempotency.retryable');
        $durable = ($status >= 200 && $status < 300) || $status === 422;

        // Once anything went out, every verdict is durable: a retry with the
        // same key must replay, never resend.
        if ((! $retryable && $durable) || self::somethingWasSent($request)) {
            $body = $response instanceof JsonResponse
                ? $response->getData(true)
                : json_decode((string) $response->getContent(), true);

            $row->complete($status, is_array($body) ? $body : null, $request->attributes->get('idempotency.send_log_id'));
        } else {
            $row->release();
        }

        return $response;
    }

    /** Whether this request handed at least one message to the provider. */
    protected static function somethingWasSent(Request $request): bool
    {
        return $request->attributes->get('idempotency.send_log_id') !== null
            || (bool) $request->attributes->get('idempotency.sent');
    }

    protected function withKey(Response $response, string $raw): Response
    {
        $response->headers->set(self::HEADER, $raw);

        return $response;
    }

    /** The request-body fingerprint: sha256 over canonical (key-sorted) JSON. */
    public static function hashBody(array $body): string
    {
        return hash('sha256', (string) json_encode(self::canonical($body), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** Recursively key-sort associative arrays; lists keep their order. */
    protected static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map([self::class, 'canonical'], $value);
        }

        ksort($value);

        return array_map([self::class, 'canonical'], $value);
    }
}
