# Sendscape

Open-source email platform: a transactional email API, broadcasts, automations, contacts, inbound email, webhooks and an MCP
server for AI assistants - in one app you can host yourself.

Sendscape Community is the same product that runs
[Sendscape Cloud](https://sendscape.ai). Every feature you use to send
email is here. Cloud adds what only a hosted service needs: billing, a
managed sending reputation and our anti-abuse systems.

## What is inside

| Path | What |
|---|---|
| `apps/api` | Laravel 12 API, queue workers and scheduler (PHP 8.4, Postgres) |
| `apps/web` | Dashboard and docs (React + Vite) |
| `packages/mcp` | Local stdio MCP server (`sendscape-mcp`, MIT) |
| `docker-compose.yml` | Single-server install |

Features: REST API (`/v1/emails`, batch, idempotency), domains with DKIM / SPF / MAIL FROM and tracking domains,
contacts, groups and segments, broadcasts, visual automations, inbound
email, signed webhooks with retries, suppression lists, account health and
auto-pause, teams and roles, Google / GitHub sign-in, a remote MCP server
with OAuth, and an instance admin panel.

Sending goes through a `MailTransport` driver: **Amazon SES** (with tenants,
configuration sets and SNS events) or **any SMTP server**.

> **Status:** early public release. The SMTP *relay* daemon (customers
> sending to your instance over SMTP with their credentials) ships in a
> later release; the API, dashboard, broadcasts, automations, inbound and
> webhooks are complete.

## Quick start (Docker)

```bash
git clone https://github.com/digitalscapemy/sendscape-community.git
cd sendscape-community
cp .env.example .env          # set APP_KEY, URLs and your mail driver
docker compose up -d
docker compose exec api php artisan sendscape:install
```

Open `http://localhost:8080` and sign in with the account you just created.
See [docs/self-hosting.md](docs/self-hosting.md) for production setup
(TLS, SES or SMTP, inbound email, backups).

## Development

```bash
# API
cd apps/api && composer install && cp .env.example .env && php artisan key:generate
php artisan migrate && php artisan serve --port=8002

# Dashboard
cd apps/web && npm ci && npm run dev
```

Tests: `cd apps/api && php vendor/bin/phpunit` and `cd apps/web && npm run lint`.

## Community and Cloud

| | Community | Cloud |
|---|---|---|
| Every sending feature (API, SMTP, broadcasts, automations, inbound, webhooks, MCP) | Yes | Yes |
| Instance admin: users, limits, regions, templates, suppressions, send log | Yes | Yes |
| Basic safety: bounce / complaint auto-pause, signup email check, Turnstile | Yes | Yes |
| Billing, plans, credits, invoices | - | Yes |
| Managed SES pool and sending reputation | - | Yes |
| Advanced anti-abuse (phishing and brand detection, risk scoring) | - | Yes |

Anti-abuse heuristics stay closed for the same reason spam filters do:
publishing them tells spammers how to get past them.

## License

Sendscape Community is licensed under the
[GNU Affero General Public License v3.0](LICENSE). The MCP package in
`packages/mcp` is MIT. "Sendscape" and the logo are trademarks - see
[TRADEMARKS.md](TRADEMARKS.md).

Contributions need a signed CLA - see [CONTRIBUTING.md](CONTRIBUTING.md).
Security issues: [SECURITY.md](SECURITY.md).
