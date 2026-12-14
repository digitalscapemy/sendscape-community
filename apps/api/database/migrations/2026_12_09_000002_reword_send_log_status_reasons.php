<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Reasons are customer-facing: drop the provider name from rows already written. */
    public function up(): void
    {
        foreach ([
            'No final result from AWS after 48 hours' => 'No final result after 48 hours',
            'AWS is holding it back, retrying' => 'Sending deferred, retrying',
            'AWS internal error, retrying' => 'Internal delivery error, retrying',
        ] as $old => $new) {
            DB::table('send_logs')->where('status_reason', 'like', '%'.$old.'%')->orderBy('id')->select(['id', 'status_reason'])
                ->chunkById(500, function ($rows) use ($old, $new) {
                    foreach ($rows as $row) {
                        DB::table('send_logs')->where('id', $row->id)->update(['status_reason' => str_replace($old, $new, $row->status_reason)]);
                    }
                });
        }
    }

    public function down(): void {}
};
