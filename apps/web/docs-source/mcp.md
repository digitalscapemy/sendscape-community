# MCP server (AI assistants)

Sendscape runs a remote MCP server at `{{PUBLIC_API_URL}}/mcp` (streamable HTTP). An AI assistant connected to it can send email and manage the account by asking - no integration code.

## Connect

- **OAuth** (claude.ai, ChatGPT, Cursor, Claude Code): add the URL. The client discovers the authorization server, registers itself, and opens Sendscape to sign in; the person picks which account the assistant may use and approves. Disconnect under AI Assistants in the dashboard.
- **API key**: send `Authorization: Bearer ss_...`. A full-access key can use every tool on its own account; a sending-only key sees only `send_email` and `send_batch_emails`; a domain-bound key can only send from its domain (`key_domain_mismatch` otherwise).

```
claude mcp add --transport http sendscape {{PUBLIC_API_URL}}/mcp
claude mcp add --transport http sendscape {{PUBLIC_API_URL}}/mcp --header "Authorization: Bearer YOUR_API_KEY"
```

## Tools

- Email: `send_email`, `send_batch_emails`, `list_emails`, `get_email`
- Account: `get_account_overview`, `get_send_stats`
- Domains: `list_domains`, `get_domain`, `add_domain`, `verify_domain`
- Contacts: `list_contacts`, `add_contacts`, `update_contact`, `delete_contact`, `list_contact_groups`, `create_contact_group`, `list_segments`
- Broadcasts: `list_broadcasts`, `get_broadcast`, `create_broadcast`, `update_broadcast`, `count_broadcast_audience`, `send_test_broadcast`, `send_broadcast`, `cancel_broadcast`
- Suppressions: `list_suppressions`, `add_suppression`, `remove_suppression`
- Webhooks: `list_webhooks`, `create_webhook`, `delete_webhook`, `list_webhook_deliveries`
- Files: `show_upload_box`, `create_upload`, `upload_from_url`, `get_upload`

Tools the connection may not use are not listed. Over OAuth the connected person's team role applies (a viewer can read but not send or change anything).

## Rules

- `send_email` and `send_batch_emails` run through the same rails as `POST /v1/emails`: verified `from` domain, suppression list, quotas, reputation pause. Refusals come back as tool errors carrying the same codes (`domain_not_verified`, `recipient_suppressed`, `quota_exceeded`, ...).
- Attachments on `send_email`: pass `attachments[].path` with a public https URL and Sendscape downloads the file at send time (nothing is stored). Base64 `content` also works but has to travel inside the tool call, so keep it for small files. Images in the body go in as `<img src="https://...">` from wherever you already host them, or as an attachment with `content_id` referenced as `cid:`. A file the user drops into the chat goes up with `show_upload_box` (or `create_upload` / `upload_from_url`) and is attached by `attachments[].upload_id`. Uploads are email attachments only, not file storage: each is deleted 7 days after upload and an account holds at most 100 MB of them. The hosted server cannot read files on the user's computer - for those, use the local server below.
- `send_broadcast`, `delete_contact`, `delete_webhook` and `remove_suppression` are two-step: called without `confirm: true` they change nothing and return a summary to show the user. Only a second call with `confirm: true` acts.
- `create_broadcast` always saves a draft. `send_test_broadcast` is limited to 6 per minute and 30 per hour.
- Sandbox: send to `delivered@sandbox.sendscape.ai` (or `bounced@`, `complained@`, `suppressed@`) to test without emailing anyone.
- Not available over MCP: deleting domains, API keys, team, billing.

## Local server for files on your computer

`npx -y sendscape-mcp` (npm package `sendscape-mcp`) is a stdio MCP server that runs on the user's machine and calls `POST /v1/emails` with an API key. Use it in clients that can start a local command (Claude Code, Claude Desktop, Cursor, VS Code). Its `send_email` accepts `attachments[].localPath`: the server reads the file, base64-encodes it and sends it as `content`, so the model never handles file bytes. Exactly one of `localPath`, `url` (https, sent as `path`) or `content` per attachment; `content_id` still makes an inline `cid:` image. It checks the same limits locally before sending (10 files, 10 MiB, blocked extensions). Tools: `send_email`, `send_batch_emails`, `get_email`, `list_emails`, `send_event`.

```
claude mcp add sendscape -e SENDSCAPE_API_KEY=YOUR_API_KEY -e SENDSCAPE_FROM="Acme <hello@yourdomain.com>" -- npx -y sendscape-mcp
```

Environment: `SENDSCAPE_API_KEY` (required), `SENDSCAPE_FROM`, `SENDSCAPE_REPLY_TO`, `SENDSCAPE_ALLOWED_DIRS` (comma-separated folders it may read attachments from; recommended), `SENDSCAPE_API_URL`. Without `SENDSCAPE_ALLOWED_DIRS` only files under the folder the server was started in can be attached, and none at all when that folder is the home folder or the filesystem root (where Claude Desktop usually starts it) - a `localPath` outside the allowed folders is refused, so set it before sending files from elsewhere. Key and credential files (`.ssh`, `.aws`, `.env*`, private keys such as `id_rsa` or `*.pem`) are refused even inside an allowed folder.
