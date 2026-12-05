<div align="center">

<a href="https://sendscape.ai">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/assets/wordmark-white.svg">
    <img alt="Sendscape" src=".github/assets/wordmark-dark.svg" width="300">
  </picture>
</a>

### The open-source email platform you can host yourself

Transactional API · Broadcasts · Visual automations · Inbound email · Webhooks · MCP for AI assistants

<p>
  <a href="LICENSE"><img alt="License: AGPL-3.0" src="https://img.shields.io/badge/license-AGPL--3.0-7c5cff?style=flat-square"></a>
  <a href="https://github.com/digitalscapemy/sendscape-community/releases"><img alt="Release" src="https://img.shields.io/github/v/release/digitalscapemy/sendscape-community?style=flat-square&color=7c5cff&include_prereleases"></a>
  <a href="https://github.com/digitalscapemy/sendscape-community/actions/workflows/ci.yml"><img alt="CI" src="https://img.shields.io/github/actions/workflow/status/digitalscapemy/sendscape-community/ci.yml?branch=main&style=flat-square&label=CI"></a>
  <img alt="PHP 8.4" src="https://img.shields.io/badge/PHP-8.4-777bb4?style=flat-square&logo=php&logoColor=white">
  <img alt="Laravel 12" src="https://img.shields.io/badge/Laravel-12-ff2d20?style=flat-square&logo=laravel&logoColor=white">
  <img alt="React 19" src="https://img.shields.io/badge/React-19-149eca?style=flat-square&logo=react&logoColor=white">
  <img alt="PostgreSQL 16" src="https://img.shields.io/badge/PostgreSQL-16-336791?style=flat-square&logo=postgresql&logoColor=white">
</p>

<p>
  <a href="#-quick-start"><b>Quick start</b></a> ·
  <a href="docs/self-hosting.md"><b>Self-hosting guide</b></a> ·
  <a href="#-sending-your-first-email"><b>API</b></a> ·
  <a href="#-community-vs-cloud"><b>Community vs Cloud</b></a> ·
  <a href="https://sendscape.ai"><b>Sendscape Cloud</b></a>
</p>

<br>

<img src=".github/assets/overview.jpg" alt="Sendscape dashboard: delivery stats, 30-day performance chart, domain health and reputation" width="100%">

</div>

<br>

## ✨ Why Sendscape

Sendscape Community is **the same product that runs [Sendscape Cloud](https://sendscape.ai)**, packaged to run on your own server. Every feature you use to send, receive and automate email is here, with no feature gates and no seat limits.

- **One app instead of five.** Transactional API, marketing broadcasts, automations, inbound email and webhooks share one contact list, one suppression list and one send log.
- **Bring your own sending.** Mail leaves through **Amazon SES** or **any SMTP server or relay**, behind a single `MailTransport` driver.
- **Built for AI assistants.** A remote MCP server with OAuth lets Claude, Cursor and other MCP clients send email and manage the account by asking.
- **Safe by default.** Bounce and complaint tracking, automatic pause on bad reputation, suppression lists and per-account limits are built in.
- **Yours to run.** AGPL-3.0, one `docker compose up`, PostgreSQL as the only dependency.

## 📸 A look inside

<table>
  <tr>
    <td width="50%"><img src=".github/assets/logs.jpg" alt="Send log with per-email delivery events"></td>
    <td width="50%"><img src=".github/assets/broadcast.jpg" alt="Broadcast editor and audience"></td>
  </tr>
  <tr>
    <td align="center"><sub><b>Send log</b>: every email, every event</sub></td>
    <td align="center"><sub><b>Broadcasts</b>: one message to a list or segment</sub></td>
  </tr>
  <tr>
    <td width="50%"><img src=".github/assets/automation.jpg" alt="Visual automation canvas"></td>
    <td width="50%"><img src=".github/assets/inbound.jpg" alt="Inbound email inbox"></td>
  </tr>
  <tr>
    <td align="center"><sub><b>Automations</b>: event-driven flows on a canvas</sub></td>
    <td align="center"><sub><b>Inbound</b>: receive email on your domains</sub></td>
  </tr>
  <tr>
    <td width="50%"><img src=".github/assets/webhooks.jpg" alt="Signed webhooks with delivery history"></td>
    <td width="50%"><img src=".github/assets/ai.jpg" alt="MCP connection for AI assistants"></td>
  </tr>
  <tr>
    <td align="center"><sub><b>Webhooks</b>: signed, retried, inspectable</sub></td>
    <td align="center"><sub><b>MCP</b>: email from your AI assistant</sub></td>
  </tr>
</table>

## 🧩 Features

<table>
  <tr>
    <td valign="top" width="50%">

**Sending**
- REST API: `POST /v1/emails`, batch up to 100 per call
- `Idempotency-Key` support for safe retries
- Attachments (URL or base64) and inline `cid:` images
- Open and click tracking with custom tracking domains
- Sandbox addresses for testing (`delivered@`, `bounced@`, `complained@`, `suppressed@`)

**Domains and deliverability**
- Guided DNS setup: DKIM, SPF, custom MAIL FROM and DMARC checks
- Suppression lists, hard-bounce and complaint handling
- Account health with automatic pause on high bounce or complaint rates
- Per-account daily and monthly limits

**Marketing**
- Contacts, groups and segments with CSV import
- Broadcasts with merge tags, test sends and automatic unsubscribe links
- Visual automations: triggers, delays, wait-for-event, conditions, contact actions and webhooks

</td>
    <td valign="top" width="50%">

**Receiving and integrations**
- Inbound email on your own domains, readable in the dashboard and via API
- Signed webhooks (`Sendscape-Signature`) with retries and delivery history
- Custom events (`POST /v1/events`) to drive automations
- Remote MCP server at `/mcp` (streamable HTTP, OAuth) plus the local `sendscape-mcp` package

**Teams and accounts**
- Teams with roles and invitations
- Email, Google or GitHub sign-in and two-factor authentication
- API keys with full or sending-only permission, stored hashed and shown once

**Instance admin**
- Users, limits, fast lane, regions, templates, suppressions and the global send log
- Integrations (OAuth, Turnstile, storage) editable from the panel
- Public signups or invitation-only mode

</td>
  </tr>
</table>

## 🚀 Quick start

You need Docker with the Compose plugin. 2 vCPU and 4 GB RAM is enough to start.

```bash
git clone https://github.com/digitalscapemy/sendscape-community.git
cd sendscape-community
cp .env.example .env

# Generate the application key and paste it into APP_KEY in .env
docker compose run --rm api php artisan key:generate --show
```

Fill in the required values in `.env`:

| Key | What to set |
|---|---|
| `APP_KEY` | the key generated above. Back it up: 2FA secrets and stored settings are encrypted with it |
| `DB_PASSWORD` | a long random password |
| `APP_URL` / `FRONTEND_URL` | public URLs of the API and the dashboard |
| `SENDSCAPE_MAIL_DRIVER` | `smtp` or `ses` |
| `MAIL_*` | the server Sendscape uses for its own email (verification codes, alerts) |

Then start everything and create the operator account:

```bash
docker compose up -d
docker compose exec api php artisan sendscape:install
```

Open **http://localhost:8080** and sign in. The API listens on **http://localhost:8000**.

> [!TIP]
> For production, put a TLS reverse proxy (Caddy, Traefik or nginx) in front of both ports.
> The [self-hosting guide](docs/self-hosting.md) covers TLS, SES and SMTP setup, inbound email, backups and updates.

## 📨 Sending your first email

Create an API key in the dashboard (**API Keys**), export it as `SENDSCAPE_API_KEY`, then:

```bash
curl -X POST http://localhost:8000/v1/emails \
  -H "Authorization: Bearer $SENDSCAPE_API_KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: welcome-42" \
  -d '{
    "from": "Acme <hello@yourdomain.com>",
    "to": ["delivered@sandbox.localhost"],
    "subject": "Hello from Sendscape",
    "html": "<p>It works.</p>"
  }'
```

A `202` response returns the email `id`. Follow its delivery with `GET /v1/emails/{id}` or a webhook.
The sandbox domain defaults to `sandbox.<dashboard host>`: sandbox sends never reach a real inbox and never count against limits.

**Connect an AI assistant** to the remote MCP server:

```bash
claude mcp add --transport http sendscape https://api.mail.example.com/mcp
```

The full reference (HTTP API, SMTP, webhooks, broadcasts, MCP, limits) lives in the **Docs** section of your dashboard.

## 🏗️ Architecture

```mermaid
flowchart LR
    A["Your app"] -->|"REST /v1"| API
    B["AI assistant"] -->|"MCP /mcp"| API
    C["Browser"] --> WEB["web<br/>React + nginx"]
    WEB -->|"/api"| API["api<br/>Laravel 12"]
    API --> DB[("PostgreSQL 16")]
    API --> Q[["Queues"]]
    S["scheduler"] --> Q
    Q --> W1["worker"]
    Q --> W2["automation-worker"]
    Q --> W3["fastlane-worker"]
    W1 --> T{"MailTransport"}
    W2 --> T
    W3 --> T
    T --> SES["Amazon SES"]
    T --> SMTP["Any SMTP relay"]
```

| Service | Role |
|---|---|
| `api` | REST API, MCP server and provider webhooks (php-fpm + nginx). Runs migrations on boot, so keep one replica |
| `web` | Dashboard and docs (React + Vite), proxies `/api` to the API |
| `worker` | Platform email, broadcasts and customer webhooks |
| `automation-worker` | Customer automations, isolated so a large enrolment never delays other mail |
| `fastlane-worker` | Dedicated queue for accounts with fast lane turned on |
| `scheduler` | Retries, pruning, digests and health checks |
| `db` | PostgreSQL 16 |

## 📁 Repository layout

| Path | Contents |
|---|---|
| [`apps/api`](apps/api) | Laravel 12 API, queue workers and scheduler (PHP 8.4, PostgreSQL) |
| [`apps/web`](apps/web) | Dashboard and docs (React 19, Vite, Tailwind CSS) |
| [`packages/mcp`](packages/mcp) | Local stdio MCP server, published on npm as `sendscape-mcp` (MIT) |
| [`docs`](docs) | Self-hosting guide |
| [`docker-compose.yml`](docker-compose.yml) | Single-server install |

## 🛠️ Development

```bash
# API on http://localhost:8002
cd apps/api
composer install && cp .env.example .env && php artisan key:generate
php artisan migrate && php artisan serve --port=8002

# Dashboard
cd apps/web
npm ci && npm run dev
```

| Check | Command |
|---|---|
| API tests | `cd apps/api && php vendor/bin/phpunit` |
| Dashboard lint and build | `cd apps/web && npm run lint && npm run build` |
| MCP typecheck and tests | `cd packages/mcp && npm run typecheck && npm test` |

CI runs all three, plus a secrets scan, on every pull request.

## 🆚 Community vs Cloud

| | Community | Cloud |
|---|:---:|:---:|
| Every sending feature: API, broadcasts, automations, inbound, webhooks, MCP | ✅ | ✅ |
| Instance admin: users, limits, regions, templates, suppressions, send log | ✅ | ✅ |
| Basic safety: bounce / complaint auto-pause, signup email check, Turnstile | ✅ | ✅ |
| Hosting, upgrades, backups and monitoring handled for you | | ✅ |
| Managed SES pool and sending reputation | | ✅ |
| Billing, plans, credits and invoices | | ✅ |
| Advanced anti-abuse (phishing and brand detection, risk scoring) | | ✅ |

Anti-abuse heuristics stay closed for the same reason spam filters do: publishing them tells spammers how to get past them.

Rather not run servers? **[Sendscape Cloud](https://sendscape.ai)** is ready in minutes.

## 🗺️ Status and roadmap

Sendscape Community is an **early public release**. The API, dashboard, broadcasts, automations, inbound email and webhooks are complete and run in production on Sendscape Cloud.

Next up:

- [ ] SMTP relay daemon, so customers can send to your instance over SMTP with their own credentials
- [ ] Bounce and DSN parsing for the generic SMTP driver
- [ ] A guided setup wizard

## 🤝 Contributing

Issues and pull requests are welcome. Read [CONTRIBUTING.md](CONTRIBUTING.md) first: every contributor signs the [CLA](CLA.md) once, through the CLA Assistant check on their first pull request.

Report security issues privately as described in [SECURITY.md](SECURITY.md), never in public issues. Everyone taking part follows the [Code of Conduct](CODE_OF_CONDUCT.md).

## 📄 License

Copyright © 2026 Digitalscape and Sendscape contributors.

| Component | License |
|---|---|
| Everything in this repository except `packages/mcp` | [GNU Affero General Public License v3.0 only](LICENSE) (`AGPL-3.0-only`) |
| [`packages/mcp`](packages/mcp) (`sendscape-mcp` on npm) | [MIT](packages/mcp/LICENSE) |
| Third-party dependencies | Their own licenses (`composer licenses`, `npx license-checker`) |
| The "Sendscape" name and logo | Not licensed: trademarks, see [TRADEMARKS.md](TRADEMARKS.md) |

<details>
<summary><b>What the AGPL means for you</b></summary>

<br>

This is a plain-language summary, not legal advice. The [LICENSE](LICENSE) text is what applies.

- **Running Sendscape unmodified**, for yourself, your company or your customers, needs nothing beyond keeping the license and copyright notices.
- **Modifying Sendscape and letting other people use it over a network** (for example, a hosted email service) means you must offer those users the complete source code of your modified version, under the AGPL (section 13).
- **Distributing Sendscape**, modified or not, means passing on the source code and the same license.
- **Calling the API** from your own application does not make that application subject to the AGPL. Neither does using the MIT-licensed `sendscape-mcp` package.
- **Running a public service on this code** requires your own name and logo. See [TRADEMARKS.md](TRADEMARKS.md).

Need different terms, such as a commercial license for a closed-source modification? Contact hello@sendscape.ai.

</details>

Full notices: [NOTICE](NOTICE). Contributions are accepted under the [CLA](CLA.md).

<div align="center">
<br>
<sub>Built by the team behind <a href="https://sendscape.ai">Sendscape Cloud</a>. If Sendscape is useful to you, a ⭐ helps others find it.</sub>
</div>
