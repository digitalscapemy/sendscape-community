<?php

use App\Support\ProviderText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bounce/delay diagnostics and SMTP responses came verbatim from the
 * provider's event feed and could name it ("Amazon SES has suppressed
 * sending...", `*.amazonses.com` hosts). New events are scrubbed on the way
 * in (ProviderText::scrub in SesEventProcessor); this cleans what is already
 * stored where customers read it: suppression details, the send-log
 * timeline, and webhook delivery payloads.
 *
 * One-way on purpose, like 2026_10_29_000001: the raw text stays in the
 * server logs only.
 */
return new class extends Migration
{
    private const NEEDLES = ['%amazonses%', '%amazonaws%', '%Amazon SES%', '%Amazon Web Services%', '%Amazon Simple Email%', '%SES%', '%AWS%', '%arn:aws%'];

    public function up(): void
    {
        $this->scrubText('suppressions', 'detail');
        $this->scrubJson('send_log_events', 'payload');
        $this->scrubJson('webhook_deliveries', 'payload');
    }

    public function down(): void
    {
        // Irreversible by design - see the class docblock.
    }

    private function scrubText(string $table, string $column): void
    {
        DB::table($table)
            ->where(fn ($q) => array_map(fn ($n) => $q->orWhere($column, 'like', $n), self::NEEDLES))
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($table, $column) {
                foreach ($rows as $row) {
                    $clean = ProviderText::scrub($row->{$column});
                    if ($clean !== $row->{$column}) {
                        DB::table($table)->where('id', $row->id)->update([$column => $clean]);
                    }
                }
            });
    }

    private function scrubJson(string $table, string $column): void
    {
        DB::table($table)
            // json on Postgres has no LIKE - cast first.
            ->where(fn ($q) => array_map(fn ($n) => $q->orWhereRaw("CAST({$column} AS TEXT) LIKE ?", [$n]), self::NEEDLES))
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($table, $column) {
                foreach ($rows as $row) {
                    $data = json_decode((string) $row->{$column}, true);
                    if (! is_array($data)) {
                        continue;
                    }

                    // Only provider-sourced fields: a customer's own subject
                    // that happens to say "AWS" must stay as they wrote it.
                    array_walk_recursive($data, function (&$value, $key) {
                        if (is_string($value) && in_array($key, ['diagnostic_code', 'smtp_response'], true)) {
                            $value = ProviderText::scrub($value);
                        }
                    });

                    $encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    if ($encoded !== $row->{$column}) {
                        DB::table($table)->where('id', $row->id)->update([$column => $encoded]);
                    }
                }
            });
    }
};
