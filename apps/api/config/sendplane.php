<?php

/*
 * Send plane: per-region SQS -> Lambda -> SES cell (infra/send-plane).
 *
 * A region sends broadcasts through its cell only when BOTH are true:
 * a stack is listed here for it, and Superadmin > Regions has its send
 * path set to "sqs". Everything else keeps sending direct from this server.
 *
 * Queue URLs, the payload bucket and the sender function are derived from
 * the stack name and services.ses.account_id - the names the CloudFormation
 * template gives them - so a new region needs one env entry, nothing else.
 */

return [
    // "ap-southeast-1=sendscape-sp-apse1,eu-west-1=sendscape-sp-euw1"
    'stacks' => collect(explode(',', (string) env('SENDPLANE_STACKS', '')))
        ->map(fn ($pair) => array_map('trim', explode('=', $pair, 2)))
        ->filter(fn ($p) => count($p) === 2 && $p[0] !== '' && $p[1] !== '')
        ->mapWithKeys(fn ($p) => [$p[0] => $p[1]])
        ->all(),

    // Consume SES events from every configured cell's events queue, not
    // only from regions sending through the plane. Turn on BEFORE removing
    // the HTTP (api/webhooks/sns) subscription for a region.
    'events' => (bool) env('SENDPLANE_EVENTS', false),

    // Enqueue only while the send queue holds less than this many seconds
    // of work at the region's bulk rate. A paused broadcast or a tripped
    // bounce breaker then lets at most this much more mail out.
    'backlog_seconds' => (int) env('SENDPLANE_BACKLOG_SECONDS', 10),

    // Messages per SendMessageBatch flush cycle, and batches in flight at once.
    'flush_every' => 50,
    'flush_concurrency' => 8,

    // Lambda sizing: one sender instance moves about this many emails per
    // second against real SES (measured ~25-30/s, kept conservative so the
    // pool is never the bottleneck). The queue pacing in Laravel is what
    // keeps the rate; the concurrency is only capacity plus a burst cap.
    'per_instance_rate' => (int) env('SENDPLANE_PER_INSTANCE_RATE', 20),
    'min_concurrency' => 2,
    // Hard ceiling regardless of what the account allows.
    'max_concurrency' => (int) env('SENDPLANE_MAX_CONCURRENCY', 100),
    // Lambda instances always left free in the account for anything else.
    'account_headroom' => 2,

    // Parallel scheduler runs of sendplane:results / sendplane:events (each
    // ~100 messages/s). Two is plenty at today's 50/s; raise with the rate.
    'result_slots' => (int) env('SENDPLANE_RESULT_SLOTS', 2),
    'event_slots' => (int) env('SENDPLANE_EVENT_SLOTS', 2),

    // A recipient handed to the plane with no result after this long is
    // failed by sendplane:sweep (never resent).
    'stuck_minutes' => (int) env('SENDPLANE_STUCK_MINUTES', 30),

    // An SES event whose send log is still `queued` (its result not in yet)
    // is put back this many seconds; after max_event_receives it is applied
    // anyway with the message id the event carries.
    'event_retry_seconds' => 15,
    'max_event_receives' => 20,
];
