# Contributing to Sendscape

Thanks for helping. A few things to know before you open a pull request.

## Contributor License Agreement

Every contributor signs our [CLA](CLA.md) once, through the CLA Assistant
check on your first pull request. It lets us ship your change in both
Sendscape Community (AGPL-3.0) and Sendscape Cloud. You keep the copyright
to your work.

Your contribution is licensed under the license of the part of the
repository it changes: AGPL-3.0 for everything except `packages/mcp`,
which is MIT.

## Before you start

- Bugs and small fixes: open a pull request directly.
- New features or larger changes: open an issue first so we can agree on
  the shape before you spend time on it.
- Security issues: never in a public issue - see [SECURITY.md](SECURITY.md).

## Development

See the README for running the API and dashboard locally.

- API: `cd apps/api && php vendor/bin/phpunit` must pass.
- Dashboard: `cd apps/web && npm run lint && npm run build` must pass.
- Add or update tests for behaviour you change.
- Keep pull requests focused: one change per pull request.

## Style

- PHP follows Laravel Pint (`vendor/bin/pint`).
- Comments explain *why*, not what the next line does.
- User-facing copy is plain, short English.
