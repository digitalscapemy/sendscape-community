# Broadcasts (marketing email)

Broadcasts send one email to a whole audience - newsletters, promotions, announcements - from the same account and verified domains as transactional email. They are a dashboard feature: there is no public API for contacts or broadcasts yet, so an integration cannot create or send one. Point the user at {{SITE_URL}}/user/contacts and {{SITE_URL}}/user/broadcasts. Automations are different: an app triggers them with `POST /v1/events/send {event, email | contact_id, payload}` and manages them under `/v1/automations` (see {{SITE_URL}}/docs/automations).

## How a broadcast is built

1. **Contacts.** Added one by one or imported from CSV at {{SITE_URL}}/user/contacts. A header row with an `email` column is enough; name columns are picked up automatically and every other column becomes a custom property (up to 20 keys, lowercase letters, digits and underscores). Contacts are organised with groups (tags) and segments.
2. **Segments.** A saved rule evaluated live at send time, for example "city is London and not in group Customers". Conditions match on email, first/last name, any property, group membership or subscription status, combined with all/any.
3. **Compose.** From any address on a verified domain, in the rich-text editor or raw HTML. Preview renders what one real contact receives; a test send delivers it to up to 3 addresses with `[TEST]` in the subject and the unsubscribe link disarmed.
4. **Send or schedule.** Immediately, or 5 minutes to 30 days ahead in the account's timezone. A scheduled broadcast can be cancelled back to a draft until it fires.

## Merge tags

Merge tags work in the subject and the body:

{{table:MERGE_TAGS}}

Contact values are HTML-escaped in the body. An unknown tag with no fallback renders as nothing, never as raw braces.

A merge tag cannot decide where a link goes: a broadcast with a tag in a link or image address (`href`, `src`, a bare URL in the text) before the domain, such as `<a href="{{lit:url}}">` or `https://{{lit:shop}}.example.com`, is refused when it is sent or scheduled (`422`). `{{lit:unsubscribe_url}}` and tags after `mailto:` / `tel:` are fine. Write the full address and put the tag after the domain instead: `https://yourshop.com/?id={{lit:id}}`.

The from address must be on the broadcast's verified sending domain; otherwise sending fails with `from_domain_mismatch`.

## Unsubscribe

Every broadcast carries an unsubscribe footer link and the RFC 8058 one-click `List-Unsubscribe` header that Gmail and Yahoo require from bulk senders - nothing to configure. Unsubscribed contacts are skipped by later broadcasts but still receive transactional email: unsubscribes and the suppression list are separate. A spam complaint on a broadcast unsubscribes the contact as well. Deleting and re-importing an unsubscribed contact does not resubscribe them.

## Plans

Marketing is a separate plan from transactional, priced by contacts stored rather than emails sent; broadcasts never use the transactional quota.

{{table:MARKETING_PLANS}}

The free marketing tier sends up to {{FREE_BROADCASTS}} broadcast emails a month and adds a small "Sent with Sendscape" footer line. Holding more contacts than the plan allows (after a downgrade, say) pauses adding contacts and sending broadcasts until the list is trimmed or the plan upgraded - contacts are never deleted.

## Delivery and reputation

Broadcasts go only to subscribed contacts, deduplicated across groups, and are sent in the background at a safe pace. Each recipient gets their own send-log row (channel `broadcast`), so statuses and webhooks work exactly as for transactional email. Bounces and complaints from broadcasts count toward the same account bounce and complaint rates (see `references/limits.md`).

Every broadcast goes out in waves: 50 recipients, then 100, 200, 1,000 and 5,000, then the rest. After each wave sending waits until most of that mail has a final status (at least 2 minutes, at most 15), then checks the bounces and complaints so far. A clean list carries on automatically; a 50,000-recipient broadcast typically finishes in one to two hours. If the first waves bounce or draw complaints well above a healthy list (for example 5 or more hard bounces in the first 50), the broadcast **pauses**: the remaining recipients stay queued, the account goes under review, and you can resume it from the broadcast page after checking the list (the waves start again from 50) or stop the rest.
