# Sendscape API

Laravel 12 application: the public REST API (`/v1`), the dashboard API
(`/api`), the remote MCP server (`/mcp`), webhooks, queue workers and the
scheduler.

```bash
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate
php artisan serve --port=8002   # the dashboard dev server proxies /api here
php artisan queue:work --queue=default,webhooks,automations,fastlane
```

Tests: `php vendor/bin/phpunit` (SQLite in memory, no network).

Mail leaves through `App\Mail\Transport\MailTransport`: the `ses` driver
(Amazon SES) or the `smtp` driver (any SMTP server), chosen with
`SENDSCAPE_MAIL_DRIVER`. Extension points for editions and plugins live in
`app/Contracts` (`QuotaPolicy`, `SendGuard`, `SendPacing`, `SignupGuard`,
`AccountHook`).

See the repository README and `docs/self-hosting.md`.
