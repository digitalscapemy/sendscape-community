---
name: sendscape
description: Send transactional email through the Sendscape HTTP API or SMTP relay, list and retrieve sent emails, send batches, and receive signed webhooks. Use when integrating Sendscape, verifying a sending domain, configuring SMTP, n8n or WordPress to send through Sendscape, verifying webhook signatures, or debugging Sendscape errors such as domain_not_verified, quota_exceeded, recipient_suppressed, too_many_recipients, invalid_api_key, insufficient_scope, key_domain_mismatch or idempotency_key_reused.
---

# Sendscape

Sendscape is a transactional and marketing email service for developers. It exposes two ways to send:

- an HTTP API at `https://api.sendscape.ai`, authenticated with a bearer API key
- a drop-in SMTP relay at `smtp.sendscape.ai`, for anything that already speaks SMTP

Both go through the same pipeline, so the same rules on verified domains, suppressions and quotas apply either way.

## Quickstart

The core of the HTTP API is `POST https://api.sendscape.ai/v1/emails` (plus `GET /v1/emails`, `GET /v1/emails/{id}` and `POST /v1/emails/batch` - see `references/api.md`):

**cURL**

```bash
curl -X POST https://api.sendscape.ai/v1/emails \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "from": "hello@yourdomain.com",
    "to": ["recipient@example.com"],
    "subject": "Hello from Sendscape",
    "html": "<p>It works!</p>"
  }'
```

**Node.js**

```javascript
const res = await fetch("https://api.sendscape.ai/v1/emails", {
  method: "POST",
  headers: {
    Authorization: "Bearer YOUR_API_KEY",
    "Content-Type": "application/json",
  },
  body: JSON.stringify({
    from: "hello@yourdomain.com",
    to: ["recipient@example.com"],
    subject: "Hello from Sendscape",
    html: "<p>It works!</p>",
  }),
})
console.log(await res.json())
```

**PHP**

```php
$ch = curl_init("https://api.sendscape.ai/v1/emails");
curl_setopt_array($ch, [
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_POST => true,
  CURLOPT_HTTPHEADER => [
    "Authorization: Bearer YOUR_API_KEY",
    "Content-Type: application/json",
  ],
  CURLOPT_POSTFIELDS => json_encode([
    "from" => "hello@yourdomain.com",
    "to" => ["recipient@example.com"],
    "subject" => "Hello from Sendscape",
    "html" => "<p>It works!</p>",
  ]),
]);
echo curl_exec($ch);
```

A successful send returns `202 Accepted`:

```http
HTTP/1.1 202 Accepted

{
  "id": 42,
  "message_id": "0107019064ab1234-56c78d90-...",
  "status": "accepted"
}
```

## Rules that trip people up

- **The `from` domain must be verified on the account.** Sending from an unverified domain fails with `domain_not_verified` - it is not a transient error and retrying will not help. A verified parent domain also covers its subdomains.
- **API keys start with `ss_`** and are passed as `Authorization: Bearer ss_...`. A token without that prefix is rejected as `missing_api_key` before it is ever looked up.
- **At least one of `html` or `text` is required.** Either alone is fine; sending both improves deliverability. Omitting both fails with `missing_body`.
- **Max 50 recipients per request.** Everyone in `to` sees each other in the To field. To send private copies, make one request per recipient.
- **Quota counts recipients, not messages.** Every address in `to` + `cc` + `bcc` uses 1 from the quota; one request to 10 addresses uses 10. A message that does not fit what is left is refused whole (`quota_exceeded`).
- **Some failures refund the quota and are safe to retry** (`provider_error`, and the `failed` send status); most 4xx errors are permanent and should not be retried blindly.
- **Errors always use the same envelope** - a machine-readable `error` code plus a human `message`. Branch on `error`, never on the message text.
- **Attachments only on the single-send endpoint** - the batch endpoint refuses them with `attachments_not_allowed_in_batch`.
- **Sending-only API keys cannot read.** `GET /v1/emails` answers `403 insufficient_scope`; create a full-access key for that.
- **Use `Idempotency-Key` on retries** so a retried timeout cannot send twice; the same key with a different body is `422 idempotency_key_reused`.
- **Test with the sandbox** - `delivered@sandbox.sendscape.ai` (or `bounced@`, `complained@`, `suppressed@`) from `onboarding@sendscape.ai` needs no verified domain and sends no real mail.

```http
HTTP/1.1 422 Unprocessable Content

{
  "error": "domain_not_verified",
  "message": "The sending domain 'example.com' is not verified for this account."
}
```

## Reference files

Read the file that matches the task; do not load them all up front.

| File | Read it when |
| --- | --- |
| `references/api.md` | Sending over HTTP: full field list (cc/bcc, headers, attachments, tags), idempotency, retrieve/list, batch, sandbox, key permissions, every error code. |
| `references/smtp.md` | Configuring an SMTP client, Laravel `.env`, WordPress, or any legacy app. |
| `references/integrations.md` | Wiring up n8n with either the HTTP Request node or the Send Email node. |
| `references/domains.md` | Verifying a sending domain: DKIM, MAIL FROM and DMARC records, Domain Connect, subdomains. |
| `references/limits.md` | Quotas and plans, log retention, send statuses, suppressions, deliverability rules. |
| `references/webhooks.md` | Receiving signed webhook events, verifying the signature, retries. |
| `references/mcp.md` | Connecting an AI assistant to a Sendscape account over MCP (OAuth or API key), the tool list, two-step confirmations, and the local `npx sendscape-mcp` server for attaching files from the user's computer. |
| `references/broadcasts.md` | Newsletters and marketing email: contacts, segments, merge tags, scheduling, unsubscribe, marketing plans. Dashboard-only - no API. |

## Links

- Documentation: https://sendscape.ai/docs
- Dashboard: https://sendscape.ai/user
- API keys: https://sendscape.ai/user/api-keys
- SMTP credentials: https://sendscape.ai/user/smtp
