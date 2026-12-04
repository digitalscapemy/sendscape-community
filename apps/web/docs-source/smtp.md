# Send via SMTP

Anything that speaks SMTP - Laravel, WordPress, legacy apps, IoT devices - can send through Sendscape without code changes. Create a credential at {{SITE_URL}}/user/smtp and plug in these settings:

{{table:SMTP_SETTINGS}}

The password is shown once, when the credential is created. The username is the visible half and starts with `ss_`.

SMTP goes through the same pipeline as the HTTP API: the from domain must be verified, suppressed recipients are rejected, and sends count against the same quota. An SMTP send that Sendscape refuses is reported back over SMTP as a failure, and appears in the send log with the `rejected` status and the same machine code the HTTP API would have returned.

## Configuration

{{snippets:smtp}}

## Notes

- Port 587 with STARTTLS is the supported combination. Do not use implicit TLS on 465.
- The `MAIL_FROM_ADDRESS` (or equivalent) must be at a verified domain, exactly as with the HTTP API.
- SMTP credentials and API keys are separate objects. An SMTP username is not a valid HTTP API bearer token, and vice versa.
