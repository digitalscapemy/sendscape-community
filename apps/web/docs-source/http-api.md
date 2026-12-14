# Send via HTTP API

Send by POSTing JSON to `{{PUBLIC_API_URL}}/v1/emails` with an API key as a bearer token: `Authorization: Bearer YOUR_API_KEY`. Keys start with `ss_` and are created at {{SITE_URL}}/user/api-keys. A key is shown once, at creation, and stored hashed - it cannot be retrieved later.

The send endpoint accepts up to 600 requests per minute per account (10/s), the batch endpoint 20, and the read endpoints 300. Above that you get `429 rate_limited` with a `Retry-After` header. The plan quota is the real send cap - the per-minute limits only stop hammering.

## Request fields

{{table:API_FIELDS}}

## Example request

{{snippets:api}}

## Advanced fields

cc, bcc, a reply-to list, custom headers, tags, an inline attachment and an `Idempotency-Key`, all in one request:

{{snippets:api_advanced}}

## Success response

Accepted sends return `202`. The `id` is the send-log entry, visible at {{SITE_URL}}/user/emails and retrievable with `GET /v1/emails/{id}`.

{{code:SUCCESS_EXAMPLE}}

## Attachments

Up to {{MAX_ATTACHMENT_MB}} MB decoded per message across at most 10 files. Each is `{filename, path | content, content_type?, content_id?}`: `path` is a public https URL Sendscape downloads once at send time (never stored; a failed download is `attachment_fetch_failed`), `content` is the file base64-encoded. Give exactly one of the two. Images in the body are best a plain `<img src="https://...">` you host yourself - Sendscape does not host files, and Drive/Dropbox share links are pages, not images. Give an image a `content_id` and reference it from the HTML as `<img src="cid:that-id">` to embed it inline. Executables and scripts are refused with `attachment_type_not_allowed`; a bad base64 body is `invalid_attachment`. Attachments are not accepted on the batch endpoint.

## Idempotency

Send the same request twice - a retried timeout, a re-run job - and the recipient gets two emails. Add an `Idempotency-Key` header (any string up to 256 characters, unique per logical send) and Sendscape remembers the outcome for {{IDEMPOTENCY_TTL_HOURS}} hours:

{{code:IDEMPOTENCY_EXAMPLE}}

Only successful sends and validation errors are remembered. A `429 quota_exceeded`, `403 account_paused` or `502 provider_error` is a verdict about that moment, so the same key can be retried later. Keys are scoped to the API key that made the request.

## Retrieve an email

`GET /v1/emails/{id}` returns the email object. An id that is not yours answers `404 not_found`, same as one that does not exist.

{{code:EMAIL_OBJECT_EXAMPLE}}

## List emails

`GET /v1/emails` lists your emails newest first, up to 100 per page, with an opaque cursor:

{{table:LIST_PARAMS}}

{{code:LIST_EXAMPLE}}

Walk pages by passing `next_cursor` back as `cursor` until `has_more` is false. Sends made while you walk do not shift the pages.

## Send a batch

`POST /v1/emails/batch` takes a JSON array of up to {{MAX_BATCH}} messages, each shaped exactly like a single send (no attachments):

{{code:BATCH_REQUEST_EXAMPLE}}

Every message is validated before any is sent; one malformed message fails the whole call and nothing goes out:

{{code:BATCH_VALIDATION_EXAMPLE}}

A valid batch is sent in order, each message charged to the quota per recipient and given its own result in the same position - one suppressed recipient never sinks the rest:

{{code:BATCH_RESPONSE_EXAMPLE}}

If the account hits its quota (or is paused) part-way, the remaining entries carry that same error without being attempted. An `Idempotency-Key` on a batch replays the whole result array.

## Sandbox addresses

Send to these recipients from any verified domain - or from `onboarding@sendscape.ai` before you have one - to exercise the full pipeline without real mail, quota, or a suppression entry. Webhooks fire exactly as they would for a real message.

{{table:SANDBOX_ADDRESSES}}

Sandbox and real recipients cannot be mixed in one message (`sandbox_mixed_recipients`), and only those four mailboxes exist under the sandbox domain.

## API key permissions

{{table:API_KEY_PERMISSIONS}}

A key can also be bound to one sending domain when it is created: it may then send only from that domain or its subdomains, and answers `403 key_domain_mismatch` otherwise. It also reads only its own domain's mail (`GET /v1/emails` and received email list just that domain; another domain's email is `404`), and account-wide endpoints answer `403 key_domain_bound`: `POST /v1/events/send`, `/v1/events`, `/v1/automations` and `PUT /v1/account/limit/custom` (plus `/enable`). A bound key whose domain is deleted stops working - it never becomes wider.

The `from` field must be exactly one mailbox: `you@yourdomain.com` or `Name <you@yourdomain.com>`. A list such as `a@x.com,b@y.com` is refused with a `422` field error on `from` (`invalid_from` in other channels). Quote a display name that contains a comma or other punctuation: `"Acme, Inc" <you@yourdomain.com>`.

## Errors

Errors use a consistent envelope: an `error` machine code plus a human-readable `message`. Always branch on `error`.

{{table:API_ERRORS}}

{{code:ERROR_EXAMPLE}}

Field validation failures are the one exception to the envelope: they return Laravel's standard `422` shape, with a top-level `message` and a per-field `errors` object.

## Retry guidance

- `502 provider_error` - the mail provider could not send the message and the quota was refunded. Safe to retry, ideally with backoff and the same `Idempotency-Key`.
- `503 sending_unavailable` - sending from this region is temporarily unavailable, for a reason unrelated to your account, and the quota was refunded. Safe to retry later with the same `Idempotency-Key`.
- `429 quota_exceeded` - nothing is queued. Retry after the daily or monthly quota resets, not immediately.
- `429 rate_limited` - wait for `Retry-After` seconds.
- `409 idempotency_in_progress` - the first request is still running; retry in a few seconds with the same key.
- `401`, `403`, `404` and the remaining `422` codes are permanent for that request. Fix the cause (verify the domain, remove the suppressed recipient, shorten the recipient list) rather than retrying.
