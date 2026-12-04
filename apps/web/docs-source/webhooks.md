# Webhooks

Register an HTTPS endpoint at {{SITE_URL}}/user/webhooks and Sendscape POSTs a signed JSON event every time one of your emails moves. Endpoints are owner/admin only; each plan allows a number of them.

## Events

{{table:WEBHOOK_EVENTS}}

`data` for every `email.*` event is the same email object `GET /v1/emails/{id}` returns (id, message_id, from, to, cc, bcc, reply_to, subject, tags, status, error, channel, created_at, last_event_at, bounce_type, opened_at, clicked_at, open_count, click_count), plus the extra fields above.

## Delays, opens and clicks

- `email.delivery_delayed` means the receiving server refused the message for now and the provider is retrying (for up to 14 hours). The email's `status` is `delayed` until it settles to `delivered` or `bounced`; nothing is suppressed. `delay.type` is the provider's reason (`MailboxFull`, `RecipientServerError`, `SpamDetected`, ...).
- `email.opened` and `email.clicked` only fire for domains where tracking is switched on (domain page → Open and click tracking; off by default). Opens need HTML mail and an image-loading client; a link marked `data-no-track` is never rewritten. `bot` is `true` when the provider judged the event automated (a security scanner), `false` when it looked human, `null` when it could not tell - most senders ignore `bot: true` when counting.
- Every distinct open or click is its own event; a redelivered notification is not (same `Sendscape-Event-Id`).

## A delivery

{{code:WEBHOOK_EXAMPLE}}

- `Sendscape-Event-Id` is stable for one event across every endpoint and every retry - use it to deduplicate.
- `Sendscape-Delivery-Id` identifies one attempt series to one endpoint; it is what the dashboard shows.
- Answer any `2xx` within 10 seconds. Anything else - or a timeout, or a redirect - counts as a failure.

## Verify the signature

Every delivery carries `Sendscape-Timestamp` (Unix seconds) and `Sendscape-Signature: v1=<hex>`, where the hex is HMAC-SHA256 over `"{timestamp}.{raw body}"` with the endpoint's secret (shown once when you create the endpoint or rotate its secret). Compute the same thing over the exact bytes you received, compare in constant time, and reject timestamps more than 5 minutes off.

PHP:

{{code:WEBHOOK_VERIFY_PHP}}

Node (Express):

{{code:WEBHOOK_VERIFY_NODE}}

Never re-serialise the JSON before hashing - key order or whitespace changes break the signature.

## Retries

A failed attempt is retried on this schedule, then the delivery is marked failed:

{{table:WEBHOOK_RETRY_SCHEDULE}}

After 50 consecutive final failures the endpoint is switched off and the account owner is emailed. Re-enable it from the dashboard once it is reachable again; events that arrived while it was off are not queued. Any failed delivery can be retried by hand from its deliveries list.

## URL requirements

- `https://` on a public hostname that resolves to a public IP address; port 443 (or 8443).
- No credentials in the URL, no redirects - the request is not followed.
- The URL is re-checked before every attempt.

## Testing

"Send test" on the dashboard POSTs a signed `webhook.test` event and shows the response code. For the real events, send to a sandbox address (`delivered@`, `bounced@` or `complained@sandbox.sendscape.ai`) - it produces the same `email.sent` and follow-up events as a real message without mail leaving or quota being used.
