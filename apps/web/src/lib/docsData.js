// Single source of truth for the reference tables in the developer docs.
//
// Both the docs page (src/pages/Docs.jsx) and the Claude Skill generator
// (scripts/gen-skill.mjs) read from here, so the endpoint, request fields,
// error codes, statuses and quotas can never drift between what a human reads
// at /docs and what an AI assistant is told. Keep this file free of JSX and of
// Vite-only syntax - the generator imports it from plain Node.

// Explicit .js extension: scripts/gen-skill.mjs imports this file from plain
// Node, which does not do extensionless resolution the way Vite does.
import { SANDBOX_DOMAIN, SANDBOX_FROM, SMTP_HOST } from './snippets.js'
import { FREE, PLAN_CATALOG, num, planPrice, priceLabel } from './planCatalog.js'

// One page per entry at /docs/<id> (src/pages/Docs.jsx renders the bodies).
// Each is its own URL so it can rank and be cited for its own question,
// instead of the whole reference competing as one page. `nav` labels the
// sidebar, `h1` heads the page, `title`/`description` are its meta, and
// `summary` is the line on the /docs index. The ids are the old /docs#ids, so
// /docs#webhooks still lands on /docs/webhooks.
export const DOC_PAGES = [
  {
    id: 'verify-domain',
    nav: 'Verify a domain',
    h1: 'Verify a sending domain',
    title: 'Verify a Sending Domain: DKIM, SPF, MAIL FROM | Sendscape',
    description:
      'Add the DKIM, MX and SPF records Sendscape generates, or let Domain Connect add them, and send from any address on your domain and its subdomains.',
    summary: 'DNS records for DKIM signing and sender branding, and how verification works.',
  },
  {
    id: 'http-api',
    nav: 'HTTP API',
    h1: 'Send email with the HTTP API',
    title: 'Email API Reference - POST /v1/emails | Sendscape Docs',
    description:
      'Send email with one authenticated POST: request fields, errors, attachments, idempotency keys, batch sends, sandbox addresses and API key permissions.',
    summary: 'Request fields, errors, batch sends, idempotency, sandbox and key permissions.',
  },
  {
    id: 'smtp',
    nav: 'SMTP relay',
    h1: 'Send email over SMTP',
    title: 'SMTP Relay Settings: Host, Port 587, STARTTLS | Sendscape',
    description:
      'Host, port, encryption and credentials for the Sendscape SMTP relay, with ready-to-paste settings for Laravel, Node.js and WordPress.',
    summary: 'Host, port and credentials for apps, WordPress and anything that speaks SMTP.',
  },
  {
    id: 'n8n',
    nav: 'n8n',
    h1: 'Send email from n8n',
    title: 'Send Email from n8n - HTTP Request or SMTP | Sendscape Docs',
    description:
      'Send email from an n8n workflow with the built-in HTTP Request node and an API key, or the Send Email node and an SMTP credential. No custom node needed.',
    summary: 'Built-in HTTP Request or Send Email nodes - no custom node needed.',
  },
  {
    id: 'webhooks',
    nav: 'Webhooks',
    h1: 'Webhooks',
    title: 'Email Webhooks: Events, Signatures, Retries | Sendscape',
    description:
      'Receive signed JSON events when an email is delivered, delayed, bounced, complained, opened or clicked. Verify the HMAC signature and handle retries.',
    summary: 'Signed delivery, bounce, complaint, open and click events, with retries.',
  },
  {
    id: 'broadcasts',
    nav: 'Broadcasts',
    h1: 'Broadcasts (marketing email)',
    title: 'Newsletters, Segments and Merge Tags | Sendscape Docs',
    description:
      'Send newsletters to contact groups or live segments: CSV import, custom properties, merge tags, preview, test sends, scheduling and one-click unsubscribe.',
    summary: 'Contacts, segments, merge tags, scheduling and one-click unsubscribe.',
  },
  {
    id: 'quotas',
    nav: 'Plans and quotas',
    h1: 'Plans, quotas and extra emails',
    title: 'Plans, Quotas and Extra Emails | Sendscape Docs',
    description:
      'How daily and monthly sending quotas are counted and reset, what each transactional and marketing plan includes, and how opt-in extra emails work.',
    summary: 'What each plan includes, how quotas count and reset, and extra emails.',
  },
  {
    id: 'send-statuses',
    nav: 'Send statuses',
    h1: 'Send statuses',
    title: 'Email Send Statuses Explained | Sendscape Docs',
    description:
      'What accepted, delivered, delayed, bounced, complained, rejected and failed mean for an email sent through Sendscape, and where to see the reason.',
    summary: 'What every status in the send log means.',
  },
  {
    id: 'deliverability',
    nav: 'Deliverability',
    h1: 'Suppressions and deliverability',
    title: 'Suppression List and Deliverability Rules | Sendscape Docs',
    description:
      'How hard bounces and spam complaints are suppressed, the bounce and complaint limits that open a review or pause sending, and list hygiene that keeps rates healthy.',
    summary: 'Automatic suppression, sending thresholds and list hygiene.',
  },
  {
    id: 'mcp',
    nav: 'MCP server',
    h1: 'Connect Claude, ChatGPT or Cursor (MCP)',
    title: 'Sendscape MCP Server for Claude, ChatGPT and Cursor | Sendscape Docs',
    description:
      'Connect an AI assistant to your Sendscape account over MCP: send email, check delivery, manage domains, contacts and broadcasts by asking. OAuth or API key.',
    summary: 'Let an AI assistant send email and manage your account over MCP.',
  },
  {
    id: 'ai-agents',
    nav: 'AI coding assistants',
    h1: 'Use Sendscape with AI coding assistants',
    title: 'Sendscape Skill for Claude Code and Cursor | Sendscape Docs',
    description:
      'Install the Sendscape skill so Claude Code, Cursor and other AI coding assistants write integration code against the real API instead of guessing.',
    summary: 'A skill bundle that teaches your assistant the real API.',
  },
]

export function docPage(id) {
  return DOC_PAGES.find((p) => p.id === id) || null
}

export const API_FIELDS = {
  head: ['Field', 'Type', 'Required', 'Notes'],
  rows: [
    ['from', 'string', 'Yes', `Exactly one sender address, either "Acme <hello@yourdomain.com>" or a bare address. Quote a display name that contains a comma: "Acme, Inc" <hello@yourdomain.com>. The domain must be verified on your account; a verified parent domain also covers its subdomains. ${SANDBOX_FROM} is accepted only when every recipient is a sandbox address.`],
    ['to', 'string | array', 'Yes', 'A single recipient, or an array of addresses. Everyone listed gets the same email and can see each other in the To field - to send each person a private copy, make one request per recipient. to + cc + bcc together may not exceed 50, and every recipient counts once against your quota (one email to 10 addresses uses 10).'],
    ['cc', 'string | array', 'No', 'Carbon-copy recipients. Same cap and suppression rules as to.'],
    ['bcc', 'string | array', 'No', 'Blind-copy recipients - never visible to the others. Same cap and suppression rules.'],
    ['subject', 'string', 'Yes', 'Max 255 characters.'],
    ['html', 'string', 'No*', 'HTML body. At least one of html or text is required.'],
    ['text', 'string', 'No*', 'Plain-text body. Sending it alongside html helps deliverability.'],
    ['reply_to', 'string | array', 'No', 'One or more Reply-To addresses (max 10).'],
    ['headers', 'object', 'No', 'Up to 10 custom headers, e.g. {"X-Entity-Ref-ID": "order-42"}. Names use letters, digits and hyphens; values are one line. Headers the mail system owns (From, To, Cc, Bcc, Subject, Date, Message-ID, Content-*, List-Unsubscribe-Post and headers reserved by the mail provider) are refused with invalid_header. List-Unsubscribe is allowed.'],
    ['attachments', 'array', 'No', 'Up to 10 files as {filename, path | content | upload_id, content_type?, content_id?}. path is a public https URL, content is base64, upload_id is a file uploaded over MCP; 10 MB decoded in total. Executables and scripts are refused. Set content_id to embed an image inline via cid:. Not accepted on the batch endpoint.'],
    ['tags', 'array', 'No', 'Up to 10 {name, value} pairs (letters, digits, - and _, max 256 chars each). Returned on the email object and filterable with GET /v1/emails?tag=name:value.'],
  ],
}

export const API_ERRORS = {
  head: ['Status', 'Code', 'Meaning'],
  rows: [
    ['401', 'missing_api_key', 'No Authorization header, or the token does not start with ss_.'],
    ['401', 'invalid_api_key', 'The key was not found or has been revoked.'],
    ['401', 'expired_api_key', 'The key passed its expiry date. Create a new one.'],
    ['403', 'insufficient_scope', 'A sending-only key was used on a read endpoint. Use a full-access key.'],
    ['403', 'key_domain_mismatch', 'The key is bound to a different sending domain than the from address.'],
    ['403', 'key_domain_bound', 'A key bound to one domain called an account-wide endpoint: POST /v1/events/send, /v1/automations, /v1/events or changing the custom sending limit. Use an unbound key.'],
    ['403', 'custom_limit_dashboard_only', 'An API key tried to raise or remove the custom sending limit, or re-enable sending past it. Keys can only add or lower it; do the rest in the dashboard.'],
    ['422', '(validation)', 'A field failed validation. Standard envelope with "message" and per-field "errors".'],
    ['422', 'missing_body', 'Neither html nor text was provided.'],
    ['422', 'invalid_from', 'from is not exactly one email address (for example a comma-separated list). Use you@yourdomain.com or Name <you@yourdomain.com>, and quote a display name that contains a comma: "Acme, Inc" <you@yourdomain.com>. POST /v1/emails reports this as a field error on from.'],
    ['422', 'from_domain_mismatch', 'The from address of a broadcast (or automation email) is not on the verified sending domain it was checked against. Pick a from address on that domain.'],
    ['422', 'domain_not_verified', 'The from domain is not verified on your account.'],
    ['422', 'recipient_suppressed', 'A recipient is on your suppression list.'],
    ['422', 'too_many_recipients', 'More than 50 recipients (to + cc + bcc) in one message.'],
    ['422', 'invalid_header', 'A custom header uses a reserved name, a bad character, or a list instead of an object.'],
    ['422', 'invalid_tag', 'A tag name or value is outside letters, digits, - and _.'],
    ['422', 'invalid_attachment', 'An attachment has no filename, is not valid base64, or has a bad content type.'],
    ['422', 'attachments_too_large', 'Attachments exceed 10 MB decoded in total.'],
    ['422', 'attachment_type_not_allowed', 'Executable or script attachments are refused.'],
    ['422', 'attachments_not_allowed_in_batch', 'Attachments are only accepted on POST /v1/emails.'],
    ['422', 'invalid_batch', 'The batch body is not a JSON array of 1 to 100 messages.'],
    ['422', 'batch_validation_failed', 'One or more batch messages failed validation. Nothing was sent; see errors by index.'],
    ['422', 'invalid_cursor', 'The list cursor was not one this API issued.'],
    ['422', 'idempotency_key_reused', 'The Idempotency-Key was already used with a different request body.'],
    ['422', 'idempotency_key_invalid', 'The Idempotency-Key is longer than 256 characters.'],
    ['422', 'sandbox_mixed_recipients', 'Sandbox and real recipients cannot be mixed in one message.'],
    ['422', 'invalid_sandbox_address', `Only delivered@, bounced@, complained@ and suppressed@${SANDBOX_DOMAIN} exist.`],
    ['403', 'account_paused', 'Your account is paused and cannot send.'],
    ['403', 'account_suspended', 'The account has been suspended. Contact support.'],
    ['403', 'tenant_paused', 'The mail provider paused this account for reputation. Contact support.'],
    ['403', 'domain_disabled', 'Sending from this domain is stopped because its own bounce or complaint rate went over the limit. Contact support to re-enable it.'],
    ['404', 'not_found', 'No email with that id on your account.'],
    ['405', 'method_not_allowed', 'The endpoint exists but does not accept that HTTP method.'],
    ['409', 'idempotency_in_progress', 'A request with the same Idempotency-Key is still being processed. Retry shortly.'],
    ['413', 'payload_too_large', 'The request body is over the size limit (about 15 MB).'],
    ['429', 'quota_exceeded', 'Your daily or monthly sending quota (or its pay-as-you-go cap) has been reached. Retry after it resets.'],
    ['429', 'custom_limit_reached', 'Your own custom sending limit for this period was reached. Re-enable sending or raise the limit.'],
    ['429', 'rate_limited', 'Too many requests in a minute (600 sends, 20 batches, 300 reads). Retry after the Retry-After header.'],
    ['502', 'provider_error', 'The mail provider could not send the message. Your quota is refunded - safe to retry.'],
    ['503', 'sending_unavailable', 'Sending from this region is temporarily unavailable, for a reason unrelated to your account. Your quota is refunded - safe to retry later.'],
  ],
}

// The send-log vocabulary in plain language. The docs page renders the first
// column with the real StatusPill so the reference looks exactly like the
// Emails page it explains.
export const SEND_STATUSES = {
  head: ['Status', 'What it means'],
  rows: [
    ['queued', 'We accepted the message and it is waiting a moment for room at the mail provider during a busy period. It is sent automatically, usually within seconds; do not resend it. It then moves to accepted (and an email.sent webhook fires).'],
    ['accepted', 'We handed the message to the mail servers and it is on its way. This is the normal result of a successful send.'],
    ['delayed', 'The receiving server refused the message for now (mailbox full, greylisting, a busy server) and the mail provider is retrying for up to 14 hours. It settles to delivered or bounced; nothing is suppressed. Each retry notice fires an email.delivery_delayed webhook.'],
    ['delivered', 'The receiving mail server confirmed it took the message for the recipient. Most sends go from Accepted to Delivered within seconds.'],
    ['bounced', 'The receiving server refused the message. A permanent bounce (the address does not exist, the mailbox is closed) adds the address to your suppression list automatically. A soft bounce (mailbox full, message expired in transit) does not - the email is marked bounced and you may send to the address again later. Webhooks carry bounce.type to tell them apart.'],
    ['complained', 'The recipient marked the email as spam. The address is suppressed automatically, and a high complaint rate can pause your account.'],
    ['rejected', 'Sendscape refused the message before it left - over quota, a suppressed recipient, an unverified sending domain, or a paused account. Nothing was sent and no quota was used.'],
    ['failed', 'The mail provider returned an error while we were sending. Your quota is refunded, so it is safe to retry.'],
  ],
}

// Broadcast merge tags. Rendered on the Docs page only - the skill bundle
// covers the API surface, and broadcasts are a dashboard product.
export const MERGE_TAGS = {
  head: ['Tag', 'Renders as'],
  rows: [
    ['{{first_name}}', "The contact's first name"],
    ['{{last_name}}', "The contact's last name"],
    ['{{email}}', "The contact's email address"],
    ['{{unsubscribe_url}}', 'Their personal unsubscribe link (HTML mode - otherwise the footer carries it)'],
    ['{{city}}', 'Any custom property, by its key - set on the contact or imported as an extra CSV column'],
    ['{{first_name|there}}', 'A fallback after the pipe is used when the value is blank'],
  ],
}

export const PLANS = {
  head: ['Plan', 'Price', 'Emails / month', 'Emails / day', 'Domains'],
  rows: PLAN_CATALOG.data.map((p) => [
    p.label,
    planPrice(p) > 0 ? `${priceLabel(planPrice(p))}/mo` : 'Free',
    num(p.monthly_limit),
    num(p.daily_limit),
    num(p.domain_limit),
  ]),
}

// Marketing is priced by contacts STORED, not emails sent - broadcast sends
// never touch the transactional quota above.
export const MARKETING_PLANS = {
  head: ['Plan', 'Price', 'Contacts', 'Broadcast sending'],
  rows: PLAN_CATALOG.marketing.map((p) => [
    p.label.replace('Marketing ', ''),
    planPrice(p) > 0 ? `${priceLabel(planPrice(p))}/mo` : 'Free',
    num(p.contact_limit),
    planPrice(p) > 0 ? 'Unlimited' : `${FREE.broadcasts} emails / month`,
  ]),
}

export const SUCCESS_EXAMPLE = `HTTP/1.1 202 Accepted

{
  "id": 42,
  "message_id": "0107019064ab1234-56c78d90-...",
  "status": "accepted"
}`

export const ERROR_EXAMPLE = `HTTP/1.1 422 Unprocessable Content

{
  "error": "domain_not_verified",
  "message": "The sending domain 'example.com' is not verified for this account."
}`

// SMTP connection settings, shared by the docs table and the skill reference.
// The host comes from snippets.js so every code sample stays in sync with it.
export const SMTP_SETTINGS = {
  head: ['Setting', 'Value'],
  rows: [
    ['Host', SMTP_HOST],
    ['Port', '587'],
    ['Encryption', 'STARTTLS'],
    ['Username', 'ss_... (shown on the credentials page)'],
    ['Password', 'Shown once when you create the credential'],
  ],
}

export const EMAIL_OBJECT_EXAMPLE = `HTTP/1.1 200 OK

{
  "id": 42,
  "message_id": "0107019064ab1234-56c78d90-...",
  "from": "hello@yourdomain.com",
  "to": ["user@example.com"],
  "cc": [],
  "bcc": [],
  "reply_to": ["support@yourdomain.com"],
  "subject": "Your receipt",
  "tags": [{ "name": "category", "value": "receipt" }],
  "status": "delivered",
  "error": null,
  "channel": "api",
  "created_at": "2026-09-07T02:15:02+00:00",
  "last_event_at": "2026-09-07T02:15:09+00:00",
  "bounce_type": null,
  "opened_at": "2026-09-07T02:21:40+00:00",
  "clicked_at": null,
  "open_count": 1,
  "click_count": 0
}`

export const LIST_PARAMS = {
  head: ['Parameter', 'Meaning'],
  rows: [
    ['limit', 'Page size, 1-100 (default 20).'],
    ['cursor', 'The next_cursor from the previous page. Omit for the first page.'],
    ['status', 'accepted (includes delayed and queued), queued, delayed, delivered, bounced, complained, failed (includes rejected) or rejected.'],
    ['tag', 'name or name:value - only emails carrying that tag.'],
    ['to', 'Exact recipient address (the first To).'],
    ['from', 'Exact sender address.'],
    ['since / until', 'Date (YYYY-MM-DD, whole day) or ISO 8601 timestamp bounds.'],
  ],
}

export const LIST_EXAMPLE = `GET /v1/emails?limit=2&status=delivered

{
  "data": [ { "id": 42, "...": "..." }, { "id": 41, "...": "..." } ],
  "has_more": true,
  "next_cursor": "NDE="
}`

export const BATCH_REQUEST_EXAMPLE = `POST /v1/emails/batch
Idempotency-Key: nightly-2026-09-07

[
  { "from": "hello@yourdomain.com", "to": ["a@example.com"], "subject": "Hi A", "text": "..." },
  { "from": "hello@yourdomain.com", "to": ["b@example.com"], "subject": "Hi B", "text": "..." }
]`

export const BATCH_RESPONSE_EXAMPLE = `HTTP/1.1 200 OK

{
  "data": [
    { "id": 43, "message_id": "0107...", "status": "accepted" },
    { "error": "recipient_suppressed", "message": "The recipient 'b@example.com' is on your suppression list." }
  ]
}`

export const BATCH_VALIDATION_EXAMPLE = `HTTP/1.1 422 Unprocessable Content

{
  "error": "batch_validation_failed",
  "message": "1 of 2 messages failed validation. Nothing was sent.",
  "errors": {
    "1": { "error": "validation_failed", "message": "The to.0 field must be a valid email address.", "fields": { "to.0": ["..."] } }
  }
}`

export const IDEMPOTENCY_EXAMPLE = `POST /v1/emails
Idempotency-Key: order-42-receipt

# first call -> 202 {"id": 42, ...}
# same key + same body within 24 h -> the same 202 body, plus:
Idempotency-Replayed: true
# same key + a different body -> 422 idempotency_key_reused`

export const SANDBOX_ADDRESSES = {
  head: ['Recipient', 'What happens'],
  rows: [
    [`delivered@${SANDBOX_DOMAIN}`, 'Accepted, then marked delivered. Webhooks: email.sent, email.delivered.'],
    [`bounced@${SANDBOX_DOMAIN}`, 'Accepted, then a simulated permanent bounce. Nothing is added to your suppression list.'],
    [`complained@${SANDBOX_DOMAIN}`, 'Accepted, then a simulated spam complaint. Nothing is suppressed.'],
    [`suppressed@${SANDBOX_DOMAIN}`, 'Refused with 422 recipient_suppressed, so your client can exercise that branch.'],
  ],
}

export const API_KEY_PERMISSIONS = {
  head: ['Permission', 'Can send', 'Can read emails', 'Notes'],
  rows: [
    ['full_access (default)', 'Yes', 'Yes', 'Every key created before permissions existed.'],
    ['sending_access', 'Yes', 'No', 'Read endpoints answer 403 insufficient_scope. Embed this one in apps that only send.'],
  ],
}

export const WEBHOOK_EVENTS = {
  head: ['Event', 'When', 'Extra fields in data'],
  rows: [
    ['email.sent', 'The mail servers accepted the message.', '-'],
    ['email.delivered', 'The receiving server took it (once per message).', 'delivery.timestamp, delivery.smtp_response, delivery.recipients'],
    ['email.delivery_delayed', 'Temporarily refused; the provider is retrying. One event per retry notice; settles to delivered or bounced.', 'delay.type, delay.expires_at, delay.recipients[{address, status, diagnostic_code}], delay.timestamp'],
    ['email.bounced', 'Refused by the receiving server. bounce.type Permanent = the address is now suppressed; Transient = soft bounce (mailbox full, expired), nothing suppressed.', 'bounce.type, bounce.sub_type, bounce.diagnostic_code, bounce.recipient, bounce.timestamp'],
    ['email.complained', 'Marked as spam; the address is suppressed.', 'complaint.feedback_type, complaint.recipient, complaint.timestamp'],
    ['email.failed', 'The mail provider returned an error (quota refunded), or later dropped the message as malicious content (not refunded).', 'error'],
    ['email.opened', 'The recipient loaded the tracking pixel (HTML mail, domain with open tracking on). One event per open.', 'open.ip, open.user_agent, open.timestamp, open.bot'],
    ['email.clicked', 'The recipient followed a tracked link (domain with click tracking on). One event per click.', 'click.link, click.ip, click.user_agent, click.timestamp, click.bot'],
    ['email.received', 'Mail arrived on one of your domains with receiving on (one event per domain it was addressed to). data is the received email, not a sent one - see Receiving emails.', 'data is {id, domain, from, to, subject, text, html, attachments[], spam_verdict, ...}'],
    ['suppression.created', 'An address was added to your suppression list (automatically or by you).', 'data is {id, address, reason, detail, created_at}'],
    ['suppression.deleted', 'You removed an address from the list.', 'same shape'],
  ],
}

export const WEBHOOK_EXAMPLE = `POST https://example.com/webhooks/sendscape
Content-Type: application/json
User-Agent: Sendscape-Webhooks/1.0
Sendscape-Event: email.bounced
Sendscape-Event-Id: evt_3f9c2a1b7d4e5f60718293a4b5
Sendscape-Delivery-Id: 1187
Sendscape-Timestamp: 1789000000
Sendscape-Signature: v1=8a4d1c...

{
  "type": "email.bounced",
  "id": "evt_3f9c2a1b7d4e5f60718293a4b5",
  "created_at": "2026-09-07T02:15:09+00:00",
  "data": {
    "id": 42,
    "message_id": "0107019064ab1234-56c78d90-...",
    "from": "hello@yourdomain.com",
    "to": ["user@example.com"],
    "cc": [],
    "bcc": [],
    "reply_to": [],
    "subject": "Your receipt",
    "tags": [{ "name": "category", "value": "receipt" }],
    "status": "bounced",
    "error": null,
    "channel": "api",
    "created_at": "2026-09-07T02:15:02+00:00",
    "last_event_at": "2026-09-07T02:15:09+00:00",
    "bounce_type": "Permanent",
    "opened_at": null,
    "clicked_at": null,
    "open_count": 0,
    "click_count": 0,
    "bounce": {
      "type": "Permanent",
      "sub_type": "General",
      "diagnostic_code": "smtp; 550 5.1.1 user unknown",
      "recipient": "user@example.com",
      "timestamp": "2026-09-07T02:15:09.000Z"
    }
  }
}`

export const WEBHOOK_VERIFY_PHP = `$secret = getenv('SENDSCAPE_WEBHOOK_SECRET');
$body = file_get_contents('php://input');           // the raw bytes, never re-encoded
$timestamp = $_SERVER['HTTP_SENDSCAPE_TIMESTAMP'] ?? '';
$signature = $_SERVER['HTTP_SENDSCAPE_SIGNATURE'] ?? '';

$expected = 'v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);

if (abs(time() - (int) $timestamp) > 300 || ! hash_equals($expected, $signature)) {
    http_response_code(401);
    exit;
}

$event = json_decode($body, true);
// $event['type'] e.g. "email.bounced"; $event['data'] is the email object
http_response_code(200);`

export const WEBHOOK_VERIFY_NODE = `import crypto from 'node:crypto'
import express from 'express'

const app = express()

// express.raw keeps the exact bytes - a re-serialised JSON body will not verify.
app.post('/webhooks/sendscape', express.raw({ type: 'application/json' }), (req, res) => {
  const timestamp = req.get('Sendscape-Timestamp') ?? ''
  const signature = req.get('Sendscape-Signature') ?? ''
  const expected = 'v1=' + crypto
    .createHmac('sha256', process.env.SENDSCAPE_WEBHOOK_SECRET)
    .update(\`\${timestamp}.\${req.body}\`)
    .digest('hex')

  const fresh = Math.abs(Date.now() / 1000 - Number(timestamp)) <= 300
  const valid = expected.length === signature.length
    && crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(signature))

  if (!fresh || !valid) return res.sendStatus(401)

  const event = JSON.parse(req.body)
  // event.type e.g. "email.delivered"; event.data is the email object
  res.sendStatus(200)
})`

export const WEBHOOK_RETRY_SCHEDULE = {
  head: ['Attempt', 'Delay after the previous failure'],
  rows: [
    ['1', 'immediately'],
    ['2', '1 minute'],
    ['3', '5 minutes'],
    ['4', '15 minutes'],
    ['5', '1 hour'],
    ['6', '2 hours'],
    ['7', '4 hours'],
    ['8', '8 hours (last; ~26 hours in total)'],
  ],
}

// Hard limits enforced by the backend (app/Services/SendCore.php, EmailPayload, PruneLogs).
export const MAX_RECIPIENTS_PER_MESSAGE = 50
export const MAX_ATTACHMENT_MB = 10
export const MAX_BATCH_MESSAGES = 100
export const MAX_HEADERS = 10
export const MAX_TAGS = 10
export const IDEMPOTENCY_TTL_HOURS = 24
// Retention is per plan in the catalog; docs speak of free vs paid.
export const LOG_RETENTION_DAYS = {
  free: PLAN_CATALOG.data.find((p) => p.name === 'free').log_retention_days ?? 30,
  paid: Math.max(...PLAN_CATALOG.data.filter((p) => planPrice(p) > 0).map((p) => p.log_retention_days ?? 90), 0) || 90,
}
