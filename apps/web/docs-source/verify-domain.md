# Verify a domain

Add a domain at {{SITE_URL}}/user/domains and Sendscape generates its DNS records. Create them at your DNS provider, and the dashboard checks automatically every 15 seconds until they resolve. Verification usually completes within minutes, but DNS propagation can take up to 48 hours.

## The records

- **Domain verification** - three CNAME records that set up DKIM signing. These alone make the domain verified and able to send.
- **Sender branding** - an MX record and an SPF TXT record on `send.<domain>`, the custom MAIL FROM domain. Recipients then see the customer's own domain as "mailed-by", and SPF aligns for DMARC. Sending works before these resolve.
- **DMARC (optional)** - a TXT record on `_dmarc.<domain>` such as `v=DMARC1; p=none;`. Gmail and Yahoo expect one from bulk senders. Sendscape does not create or verify it.

If the domain's DNS provider supports Domain Connect (Cloudflare does), the domain page shows an "Auto configure" button that adds the records through the provider after the user approves.

Once verified, you can send from any address at that domain - and at its subdomains. Verifying `example.com` also lets you send from `news.example.com`.

A subdomain can also be added as a domain of its own (own DKIM keys and reputation), but only after its root domain (`example.com`, `example.com.my`) is verified on the same account. Adding `news.example.com` before that is refused with `subdomain_not_allowed` (422), and the message names the root to verify first. A domain can be verified by only one account (`domain_claimed`, 409).

You can only send from verified domains. An unverified `from` fails with `domain_not_verified` (422) on the HTTP API, and is rejected the same way over SMTP.

## Open and click tracking

Tracking is a per-domain switch, off by default, on the domain's page under "Open and click tracking". See `references/limits.md` for what it does to the message.

## Plan limits

The Free plan includes {{FREE_DOMAINS}} sending domains; paid plans include more. See `references/limits.md` for the full table.

## Recommended setup

Send transactional mail from a subdomain such as `mail.yourdomain.com` - covered by the verified `yourdomain.com`, or added as its own domain after that for separate DKIM and reputation. It isolates the sending reputation of your application email from your corporate email, so a bad marketing send cannot damage delivery of password resets.
