# Quotas, statuses and deliverability

## Quotas and plans

{{table:PLANS}}

Quotas count recipients, not messages - every address in `to`, `cc` and `bcc` (or each SMTP `RCPT TO`) uses 1 from the quota, so one send to 10 addresses uses 10. A message that does not fit in what is left of the quota is refused whole, never sent to some recipients only. The daily quota resets at midnight in your account's quota timezone (set once at signup, locked); the monthly quota resets on the account's billing anniversary, not the calendar month.

Sends over quota return `429 quota_exceeded` and nothing is queued - retry after the reset. Plans are managed at {{SITE_URL}}/user/billing.

On paid plans, optional pay-as-you-go ("Extra emails") keeps sending past the monthly limit, up to a cap you pick from 100% to 1,000% of the monthly limit (400% by default). At the cap, sends return `429 quota_exceeded` until the next period.

`GET /v1/usage` (full-access key) returns every quota and limit in one call: daily and monthly emails with reset times, pay-as-you-go, the custom sending limit, contacts, domains and the send rate limit. `POST /v1/emails` and `/v1/emails/batch` responses carry `ratelimit-limit`, `ratelimit-remaining`, `ratelimit-reset`, `X-Sendscape-Daily-Quota` and `X-Sendscape-Monthly-Quota` (recipients used today / this period).

## Custom sending limit

An optional monthly cap you set yourself, below the plan limit - a guard against a leaked key or a runaway loop. Set it on the Account health page or with `PUT /v1/account/limit/custom` `{"limit": 20000}`; read it with `GET /v1/account/limit/custom`. When reached, sends return `429 custom_limit_reached` until you re-enable sending for the rest of the period in the dashboard or the period resets.

An API key can only make the cap stricter: add one, or lower the current one. Raising it, removing it (`{"limit": null}`) and re-enabling sending past it (`PUT /v1/account/limit/custom/enable`) are dashboard-only and answer `403 custom_limit_dashboard_only` over the API - tell the user to do it on the Account health page ({{SITE_URL}}/user/health) rather than retrying. A domain-bound key cannot change the limit at all (`403 key_domain_bound`).

## Log retention

Send logs are kept for {{RETENTION_FREE_DAYS}} days on Free and {{RETENTION_PAID_DAYS}} days on paid plans, following the account's current plan. After that `GET /v1/emails/{id}` answers `404` and the row leaves the dashboard - export the CSV from {{SITE_URL}}/user/emails first if you need longer history. Webhook delivery history is kept for 30 days.

## Send statuses

Every message gets a status in the send log at {{SITE_URL}}/user/emails. Most sends start as `accepted` and move on once the receiving server reports back.

{{table:SEND_STATUSES}}

## Open and click tracking

Per sending domain, off by default (domain page → Open and click tracking). Opens add a transparent pixel to HTML mail; clicks rewrite links through a tracking redirect (up to 250 links per message; add the `data-no-track` attribute to a link (`<a href="..." data-no-track>`) to leave it untouched). Counts appear on the email object (`open_count`, `click_count`, `opened_at`, `clicked_at`), on the Email Metrics timeline, and as `email.opened` / `email.clicked` webhooks. Privacy proxies and image caching make open counts approximate.

`rejected` and `failed` are the two ways a send does not go out. The codes behind a rejection are the same ones the HTTP API returns, so `references/api.md` explains any rejection reason you see in the log.

## Suppressions

When an email hard-bounces or the recipient marks it as spam, that address is automatically added to your suppression list. Each account has its own list - another customer's bounces never affect your sending. Later sends to it are rejected with `recipient_suppressed` instead of being silently dropped, so the logs stay honest. Soft bounces - a full mailbox, a message that expired in transit - mark the email `bounced` but do not suppress the address. The list is managed at {{SITE_URL}}/user/suppressions; removing an address there also clears it from the mail provider's own suppression list.

## Deliverability rules

To protect deliverability for everyone, keep your hard-bounce rate below 4% and your complaint rate below 0.08%. Going over either one (measured from 50 sends, or 30 in the last 24 hours, and never on a single complaint) puts the account **under review**: sending continues, you get an email with the numbers and what to fix, and Sendscape decides whether a pause is needed. Sending pauses automatically only when a rate goes over 5% bounces or 0.1% complaints on at least 1,000 sends, or complaints reach 1% with at least 5 of them at any volume, or when a complaint arrives on mail already flagged as likely phishing. A paused account fails every send with `account_paused` (403) but can still sign in to the dashboard. After a review or pause is lifted, only mail sent after that moment counts again.

Each sending domain is also judged on its own: when one domain's hard-bounce rate goes over 5% (10+ bounces) or its complaint rate over 0.08% (3+ complaints) on at least 100 sends in 24 hours, sending from that domain stops with `403 domain_disabled` while the account's other domains keep sending. Clean the list and contact support to re-enable it.

Every email in the send log has an Insights panel: links that point away from the sending domain, a missing DMARC record, no plain-text part, a no-reply sender, a body over 102 KB (Gmail clips it) and youtu.be links are flagged as fixes; sending from a subdomain and a custom tracking domain are recommended.

## Brand impersonation and phishing

Sendscape refuses mail that poses as another brand or looks like phishing, and pauses the account for review. A send fails with `brand_impersonation` (403) when the sender name, address or sending domain imitates a protected brand - for example "Meta Support", `fb-security@...` or `meta-help.com`. It fails with `content_blocked` (403) when the message carries strong phishing signals, such as a link to a lookalike domain, or link text that shows one site while the link goes to another. Adding or verifying a lookalike sending domain is refused with `domain_brand_impersonation`.

Promoting your own pages is fine: links to the brands' official sites (facebook.com, instagram.com, wa.me and so on) and simply mentioning a brand in the body never count against you. If you are an authorised partner who must send under a brand name, contact support@sendscape.ai.

Keeping those rates healthy is mostly list hygiene:

- Send only to recipients who opted in - never to purchased or scraped lists.
- Remove addresses that have not engaged in months before large sends.
- Include a plain-text part alongside your HTML.
- Use a subdomain (like `mail.yourdomain.com`) for transactional mail to isolate reputation.
