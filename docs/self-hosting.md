# Self-hosting Sendscape

This guide runs Sendscape Community on one server with Docker Compose.

## Requirements

- A Linux server with Docker and the Compose plugin (2 vCPU / 4 GB RAM is
  enough to start).
- Two hostnames pointing at it, for example `mail.example.com` (dashboard)
  and `api.mail.example.com` (API, MCP and webhooks).
- A way to send mail: an Amazon SES account, or any SMTP server or relay.

## 1. Configure

```bash
git clone https://github.com/digitalscapemy/sendscape-community.git
cd sendscape-community
cp .env.example .env
```

Edit `.env`:

| Key | Value |
|---|---|
| `APP_KEY` | `docker compose run --rm api php artisan key:generate --show` |
| `DB_PASSWORD` | a long random password |
| `APP_URL` | `https://api.mail.example.com` |
| `FRONTEND_URL` | `https://mail.example.com` |
| `SENDSCAPE_MAIL_DRIVER` | `smtp` or `ses` (see below) |
| `MAIL_*` | the server the platform uses for its own email (verification codes, alerts) |

Back up `APP_KEY` together with the database: two-factor secrets and stored
settings are encrypted with it, and it cannot be rotated.

## 2. Start

```bash
docker compose up -d
docker compose exec api php artisan sendscape:install
```

`sendscape:install` creates the operator (superadmin) account. To do it
unattended, set `SENDSCAPE_ADMIN_EMAIL` and `SENDSCAPE_ADMIN_PASSWORD` in
`.env` before the first start.

The dashboard listens on port 8080 and the API on port 8000. Put a TLS
reverse proxy in front of both, for example Caddy:

```
mail.example.com {
    reverse_proxy localhost:8080
}
api.mail.example.com {
    reverse_proxy localhost:8000
}
```

## 3. Choose how mail leaves

### Any SMTP server (`SENDSCAPE_MAIL_DRIVER=smtp`)

Set `SENDSCAPE_SMTP_HOST`, `_PORT`, `_USERNAME`, `_PASSWORD` and
`_ENCRYPTION`. Sendscape signs each message with the sending domain's own
DKIM key, shown on the domain page, so customers publish the records
Sendscape shows them. If your relay signs for you, set
`SENDSCAPE_SMTP_DKIM_SIGN=false`. Set `SENDSCAPE_SMTP_SPF` to the SPF
include your relay requires.

Bounces and complaints: point your relay's bounce webhook or DSN mailbox at
Sendscape where supported; otherwise only synchronous rejections are
recorded.

### Amazon SES (`SENDSCAPE_MAIL_DRIVER=ses`)

Set `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_ACCOUNT_ID` and
`SES_REGION`. Then create the configuration set and the SNS topic for
bounce, complaint and delivery events, subscribed to
`https://api.mail.example.com/api/webhooks/sns`:

```bash
docker compose exec api php artisan ses:setup-config-set
```

Request SES production access in the AWS console before sending to real
recipients.

## 4. Inbound email (optional)

Receiving mail uses SES receipt rules and an S3 bucket:

```bash
docker compose exec api php artisan inbound:provision
```

and configure the bucket in superadmin > Integrations > Amazon S3.

## Operations

- **Updates:** `git pull && docker compose up -d --build`. Migrations run on
  boot.
- **Backups:** back up the `db` volume (or `pg_dump`) and `APP_KEY`.
- **Workers:** `worker`, `automation-worker`, `fastlane-worker` and
  `scheduler` must all run. Without them mail queues up silently.
- **Logs:** `docker compose logs -f api worker`.
- **Limits:** new accounts get `SENDSCAPE_DAILY_LIMIT` /
  `SENDSCAPE_MONTHLY_LIMIT`; change any account in superadmin > Users.
- **Signups:** set `SIGNUPS_ENABLED=false` for a private (invitation-only)
  instance.
