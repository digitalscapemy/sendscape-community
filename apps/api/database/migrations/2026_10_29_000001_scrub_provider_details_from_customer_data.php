<?php

use App\Services\SendCore;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Customer-visible error text used to carry the mail provider's raw
 * exception message - endpoints, region, and on access errors an IAM ARN
 * with the account id - plus the provider's name in pause reasons and error
 * codes. The code now stores our own wording only (SendCore::*_LOG); this
 * rewrites what was already stored, everywhere a customer can read it:
 * the send log (dashboard, GET /v1/emails), pause reasons, broadcast
 * recipients/broadcasts, and the webhook delivery history's stored payloads.
 *
 * One-way on purpose: the raw text is still in the server logs, and putting
 * it back would re-expose it.
 */
return new class extends Migration
{
    public function up(): void
    {
        // send_logs: provider failures were the raw exception message. Every
        // 'failed' row that is not one of our own prefixes is one of those.
        DB::table('send_logs')
            ->where('status', 'failed')
            ->whereNotNull('error')
            ->where('error', 'not like', 'provider_error:%')
            ->where('error', 'not like', 'content_rejected:%')
            ->where('error', 'not like', 'ses_rejected:%')
            ->update(['error' => SendCore::PROVIDER_ERROR_LOG]);

        DB::table('send_logs')
            ->where('error', 'like', 'ses_rejected:%')
            ->update(['error' => DB::raw("REPLACE(error, 'ses_rejected:', 'content_rejected:')")]);

        DB::table('send_logs')
            ->where('error', 'like', 'tenant_paused: SES%')
            ->update(['error' => SendCore::TENANT_PAUSED_LOG]);

        DB::table('users')
            ->where('paused_reason', 'like', 'SES paused%')
            ->update(['paused_reason' => SendCore::TENANT_PAUSED_REASON]);

        DB::table('broadcast_recipients')->where('error', 'ses_error')->update(['error' => 'provider_error']);
        // Raw exception text (anything with a space) on a failed recipient.
        DB::table('broadcast_recipients')
            ->where('status', 'failed')
            ->where('error', 'like', '% %')
            ->update(['error' => 'internal_error']);

        DB::table('broadcasts')
            ->where('error', 'like', 'Sending stopped unexpectedly:%')
            ->update(['error' => 'Sending stopped unexpectedly. Contact support if it keeps happening.']);
        DB::table('broadcasts')
            ->where('error', 'like', 'Could not prepare the audience:%')
            ->update(['error' => 'Could not prepare the audience. Try again, or contact support if it keeps happening.']);

        $this->scrubWebhookPayloads();
    }

    public function down(): void
    {
        // Irreversible by design - see the class docblock.
    }

    /** Stored webhook payloads embed the email object, error field included. */
    protected function scrubWebhookPayloads(): void
    {
        DB::table('webhook_deliveries')
            ->where(function ($q) {
                foreach (['%ses_error%', '%ses_rejected%', '%SES paused%', '%amazonaws%', '%arn:aws%', '%AwsException%', '%Error executing%'] as $needle) {
                    // payload is json on Postgres, which has no LIKE - cast.
                    $q->orWhereRaw('CAST(payload AS TEXT) LIKE ?', [$needle]);
                }
            })
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $payload = json_decode($row->payload, true);
                    if (! is_array($payload) || ! isset($payload['data']) || ! is_array($payload['data'])) {
                        continue;
                    }

                    $error = $payload['data']['error'] ?? null;
                    if (is_string($error)) {
                        $payload['data']['error'] = match (true) {
                            str_starts_with($error, 'ses_rejected:') => 'content_rejected:'.substr($error, strlen('ses_rejected:')),
                            str_starts_with($error, 'tenant_paused: SES') => SendCore::TENANT_PAUSED_LOG,
                            str_starts_with($error, 'provider_error:'), str_starts_with($error, 'content_rejected:') => $error,
                            ($payload['data']['status'] ?? null) === 'failed' => SendCore::PROVIDER_ERROR_LOG,
                            default => $error,
                        };
                    }

                    DB::table('webhook_deliveries')->where('id', $row->id)->update([
                        'payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ]);
                }
            });
    }
};
