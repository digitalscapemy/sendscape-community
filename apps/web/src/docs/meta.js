// The documentation's information architecture, Resend/Mintlify style:
// three tabs, each a sidebar of groups, each group a list of pages. Every page
// lives at /docs/<id> (flat URLs - the tab and group are navigation only, so
// moving a page between groups never breaks a link).
//
// Plain JS with no JSX and no imports beyond plain-JS modules: the build
// scripts (publicRoutes, sitemap, llms.txt) read this from Node. Page BODIES
// live in src/docs/pages/<id>.jsx and are matched by id.
//
// title       <title> / og:title (keep under ~60 chars)
// description meta description and the lead paragraph under the h1
// summary     one line for cards, search results and llms.txt
//
// Dates come from git (src/lib/contentDates.js, regenerated with
// `npm run gen:dates`): they feed datePublished / dateModified, the sitemap
// <lastmod> and the visible "Last updated" line, so they stay one value.

import { DOCS_DATES } from '../lib/contentDates.js'

/** { published, updated } (YYYY-MM-DD) for a docs page id, or undefined. */
export function docDates(id) {
  return DOCS_DATES[id]
}

/** The newest change across all docs pages. */
export const DOCS_UPDATED = Object.values(DOCS_DATES)
  .map((d) => d.updated)
  .sort()
  .at(-1)

export const TABS = [
  { id: 'docs', label: 'Documentation', home: 'introduction' },
  { id: 'api', label: 'API Reference', home: 'http-api' },
  { id: 'kb', label: 'Knowledge Base', home: 'kb' },
]

// Groups in sidebar order, per tab. `pages` are ids into DOCS below.
export const GROUPS = [
  // Documentation
  { tab: 'docs', label: 'Get started', pages: ['introduction', 'quickstart'] },
  {
    tab: 'docs',
    label: 'Quickstarts',
    pages: ['send-with-nodejs', 'send-with-nextjs', 'send-with-php', 'send-with-laravel', 'send-with-python', 'send-with-django', 'send-with-rails', 'send-with-go', 'send-with-curl', 'smtp'],
  },
  { tab: 'docs', label: 'Sending', pages: ['send-email', 'recipients', 'attachments', 'tags', 'custom-headers', 'batch-sending', 'testing'] },
  { tab: 'docs', label: 'Domains', pages: ['verify-domain', 'tracking', 'receiving'] },
  { tab: 'docs', label: 'Access', pages: ['api-keys', 'team'] },
  { tab: 'docs', label: 'Events', pages: ['webhooks', 'send-logs'] },
  { tab: 'docs', label: 'Marketing', pages: ['contacts', 'broadcasts', 'automations'] },
  { tab: 'docs', label: 'Integrations', pages: ['n8n', 'wordpress', 'supabase'] },
  { tab: 'docs', label: 'AI', pages: ['mcp', 'mcp-local', 'ai-agents'] },

  // API Reference
  { tab: 'api', label: 'Overview', pages: ['http-api', 'api-errors', 'api-rate-limits', 'api-pagination', 'api-idempotency'] },
  { tab: 'api', label: 'Emails', pages: ['api-send-email', 'api-send-batch', 'api-retrieve-email', 'api-list-emails', 'api-received-emails'] },

  // Knowledge Base
  { tab: 'kb', label: 'Knowledge Base', pages: ['kb'] },
  { tab: 'kb', label: 'Deliverability', pages: ['deliverability', 'suppressions', 'send-statuses'] },
  { tab: 'kb', label: 'Account', pages: ['quotas'] },
  { tab: 'kb', label: 'Troubleshooting', pages: ['email-not-arriving', 'domain-not-verifying', 'smtp-errors'] },
]

// API pages show their endpoint in the header, Mintlify-style.
const ep = (method, path) => ({ method, path })

export const DOCS = [
  // ------------------------------------------------------------ Get started
  {
    id: 'introduction',
    nav: 'Introduction',
    h1: 'Sendscape documentation',
    title: 'Sendscape Documentation - Email API and SMTP Relay',
    description:
      'Sendscape is an email API and SMTP relay for developers. Send transactional email and newsletters from your own domain with one API key.',
    summary: 'What Sendscape is and where to start.',
  },
  {
    id: 'quickstart',
    nav: 'Quickstart',
    h1: 'Quickstart',
    title: 'Quickstart: Send Your First Email | Sendscape Docs',
    description: 'Send your first email with Sendscape in about five minutes: verify a domain, create an API key and make one API call or SMTP send. Free plan included.',
    summary: 'Domain, API key, first send - the five-minute path.',
  },

  // ------------------------------------------------------------- Quickstarts
  {
    id: 'send-with-nodejs',
    nav: 'Node.js',
    h1: 'Send emails with Node.js',
    title: 'Send Email with Node.js | Sendscape Docs',
    description: 'Send email from Node.js with Sendscape: call the HTTP API with fetch, or keep Nodemailer and point it at the SMTP relay. No SDK needed, copy-paste code.',
    summary: 'fetch or Nodemailer, no SDK required.',
  },
  {
    id: 'send-with-nextjs',
    nav: 'Next.js',
    h1: 'Send emails with Next.js',
    title: 'Send Email with Next.js | Sendscape Docs',
    description: 'Send email from Next.js with Sendscape: call the email API from a Route Handler or Server Action, keep the key server-side, and get a message ID back.',
    summary: 'Route Handlers and Server Actions.',
  },
  {
    id: 'send-with-php',
    nav: 'PHP',
    h1: 'Send emails with PHP',
    title: 'Send Email with PHP | Sendscape Docs',
    description: 'Send email from plain PHP with Sendscape: one cURL request to the HTTP API, or PHPMailer over the SMTP relay on port 587. Copy-paste examples.',
    summary: 'cURL or PHPMailer.',
  },
  {
    id: 'send-with-laravel',
    nav: 'Laravel',
    h1: 'Send emails with Laravel',
    title: 'Send Email with Laravel | Sendscape Docs',
    description: 'Send Laravel mail through Sendscape: point the SMTP mailer in .env at the relay and keep Mail::to(), or call the HTTP API with the Http client.',
    summary: 'Laravel Mail over SMTP, or the HTTP client.',
  },
  {
    id: 'send-with-python',
    nav: 'Python',
    h1: 'Send emails with Python',
    title: 'Send Email with Python | Sendscape Docs',
    description: 'Send email from Python with Sendscape: POST to the HTTP API with requests, or use smtplib over the SMTP relay with STARTTLS. Copy-paste examples.',
    summary: 'requests or smtplib.',
  },
  {
    id: 'send-with-django',
    nav: 'Django',
    h1: 'Send emails with Django',
    title: 'Send Email with Django | Sendscape Docs',
    description: 'Send Django email through Sendscape: set EMAIL_BACKEND and the SMTP settings, then keep using send_mail and EmailMessage as you do today.',
    summary: 'EMAIL_BACKEND settings and send_mail.',
  },
  {
    id: 'send-with-rails',
    nav: 'Ruby on Rails',
    h1: 'Send emails with Ruby on Rails',
    title: 'Send Email with Ruby on Rails | Sendscape Docs',
    description: 'Send Rails email through Sendscape: configure Action Mailer for the SMTP relay in production.rb, or call the HTTP API from Ruby with Net::HTTP.',
    summary: 'Action Mailer SMTP settings.',
  },
  {
    id: 'send-with-go',
    nav: 'Go',
    h1: 'Send emails with Go',
    title: 'Send Email with Go | Sendscape Docs',
    description: 'Send email from Go with Sendscape: POST JSON to the HTTP API with net/http, or send over the SMTP relay with net/smtp and STARTTLS. Copy-paste code.',
    summary: 'net/http or net/smtp.',
  },
  {
    id: 'smtp',
    nav: 'SMTP',
    h1: 'Send email over SMTP',
    title: 'SMTP Relay Settings: Host, Port 587, STARTTLS | Sendscape',
    description:
      'Host, port, encryption and credentials for the Sendscape SMTP relay, with ready-to-paste settings for Laravel, Node.js and WordPress.',
    summary: 'Host, port and credentials for apps, WordPress and anything that speaks SMTP.',
  },
  {
    id: 'send-with-curl',
    nav: 'cURL',
    h1: 'Send emails with cURL',
    title: 'Send Email with cURL | Sendscape Docs',
    description: 'Send a test email from your terminal with one cURL request to the Sendscape API. See the JSON body, the response with the message ID and common errors.',
    summary: 'One request from the terminal.',
  },

  // ----------------------------------------------------------------- Sending
  {
    id: 'send-email',
    nav: 'Send an email',
    h1: 'Send an email',
    title: 'Send an Email: From, To, HTML and Text | Sendscape Docs',
    description: 'The anatomy of a send: sender, recipients, subject, HTML and plain-text bodies, and what the response tells you.',
    summary: 'Sender, recipients, subject, HTML and text.',
  },
  {
    id: 'recipients',
    nav: 'Recipients',
    h1: 'Recipients, CC, BCC and Reply-To',
    title: 'Recipients, CC, BCC and Reply-To | Sendscape Docs',
    description: 'Send to several recipients at once with to, cc and bcc, set reply-to addresses, and how recipients count toward your quota.',
    summary: 'to, cc, bcc, reply_to and quota.',
  },
  {
    id: 'attachments',
    nav: 'Attachments',
    h1: 'Attachments',
    title: 'Email Attachments and Inline Images | Sendscape Docs',
    description: 'Attach files and embed inline images in Sendscape emails with base64 content or a public URL. Content IDs, size limits and which file types are blocked.',
    summary: 'Files, inline images and limits.',
  },
  {
    id: 'tags',
    nav: 'Tags',
    h1: 'Tags',
    title: 'Tag Emails for Filtering and Webhooks | Sendscape Docs',
    description: 'Label emails with name/value tags, then filter your logs and API lists by them and read them back in webhooks.',
    summary: 'Label emails, then filter by tag.',
  },
  {
    id: 'custom-headers',
    nav: 'Custom headers',
    h1: 'Custom headers',
    title: 'Custom Email Headers | Sendscape Docs',
    description: 'Add your own email headers to Sendscape messages, such as List-Unsubscribe or X-Entity-Ref-ID, and see which headers are reserved and set for you.',
    summary: 'Your own headers, and reserved ones.',
  },
  {
    id: 'batch-sending',
    nav: 'Batch sending',
    h1: 'Batch sending',
    title: 'Send Up to 100 Emails in One Request | Sendscape Docs',
    description: 'Send up to 100 different emails in a single API call, with all-or-nothing validation and one result per message.',
    summary: 'Up to 100 messages per request.',
  },
  {
    id: 'testing',
    nav: 'Testing',
    h1: 'Testing with sandbox addresses',
    title: 'Test Emails Safely with Sandbox Addresses | Sendscape Docs',
    description: 'Simulate delivered, bounced, complained and suppressed outcomes without sending real email or hurting your reputation.',
    summary: 'Simulate delivery outcomes safely.',
  },

  // ----------------------------------------------------------------- Domains
  {
    id: 'verify-domain',
    nav: 'Verify a domain',
    h1: 'Verify a sending domain',
    title: 'Verify a Sending Domain: DKIM, SPF, MAIL FROM | Sendscape',
    description:
      'Add the DKIM, MX and SPF records Sendscape generates, or let Domain Connect add them, and send from any address on your domain and its subdomains.',
    summary: 'DNS records for DKIM signing and sender branding, and how verification works.',
  },
  {
    id: 'tracking',
    nav: 'Open & click tracking',
    h1: 'Open and click tracking',
    title: 'Open and Click Tracking | Sendscape Docs',
    description: 'Turn open and click tracking on per domain, see engagement in your logs and receive email.opened and email.clicked webhooks.',
    summary: 'Per-domain opens and clicks.',
  },
  {
    id: 'receiving',
    nav: 'Receiving emails',
    h1: 'Receiving emails',
    title: 'Receive Email on Your Domain (Inbound) | Sendscape Docs',
    description:
      'Receive email on any verified domain with one MX record. Choose which addresses accept mail and get each message as a signed webhook or over the API.',
    summary: 'Inbound email per domain: MX setup, webhooks and the API.',
  },

  // ------------------------------------------------------------------ Access
  {
    id: 'api-keys',
    nav: 'API keys',
    h1: 'API keys',
    title: 'API Keys: Permissions, Domains and Expiry | Sendscape Docs',
    description: 'Create API keys with full or sending-only access, bind a key to one domain, set an expiry and revoke keys safely.',
    summary: 'Permissions, domain binding, expiry.',
  },
  {
    id: 'team',
    nav: 'Team members',
    h1: 'Team members',
    title: 'Invite Team Members and Manage Roles | Sendscape Docs',
    description: 'Invite teammates to your Sendscape account, choose each person’s role, and remove access when they leave. How many seats you get depends on your plan.',
    summary: 'Invites, roles and seats.',
  },

  // ------------------------------------------------------------------ Events
  {
    id: 'webhooks',
    nav: 'Webhooks',
    h1: 'Webhooks',
    title: 'Email Webhooks: Events, Signatures, Retries | Sendscape',
    description: 'Get a signed HTTPS callback when an email is sent, delivered, delayed, opened, clicked, bounced or complained about.',
    summary: 'Signed event callbacks, verification and retries.',
  },
  {
    id: 'send-logs',
    nav: 'Email logs',
    h1: 'Email logs',
    title: 'Email Logs, Timeline and CSV Export | Sendscape Docs',
    description: 'Every email you send in one searchable log: delivery timeline per message, filters, search, CSV export, and how long logs are kept on each plan.',
    summary: 'Timeline, filters, export, retention.',
  },

  // --------------------------------------------------------------- Marketing
  {
    id: 'contacts',
    nav: 'Contacts',
    h1: 'Contacts, groups and segments',
    title: 'Contacts, Groups, Segments and CSV Import | Sendscape',
    description: 'Import contacts from CSV, store custom properties, organise them in groups and build live segments for your broadcasts.',
    summary: 'CSV import, properties, groups, segments.',
  },
  {
    id: 'broadcasts',
    nav: 'Broadcasts',
    h1: 'Broadcasts',
    title: 'Newsletters and Broadcasts | Sendscape Docs',
    description: 'Send newsletters with Sendscape Broadcasts: write once, personalise with merge tags, send a test, schedule it and track every recipient’s delivery.',
    summary: 'Compose, personalise, schedule and track newsletters.',
  },
  {
    id: 'automations',
    nav: 'Automations',
    h1: 'Automations',
    title: 'Email Automations and Custom Events | Sendscape Docs',
    description: 'Build event-triggered email flows on a canvas: sends, delays, waits, conditions, contact updates and webhooks, started with POST /v1/events/send.',
    summary: 'Event-triggered flows, steps, events API, runs.',
  },

  // ------------------------------------------------------------ Integrations
  {
    id: 'n8n',
    nav: 'n8n',
    h1: 'Send email from n8n',
    title: 'Send Email from n8n | Sendscape Docs',
    description: 'Two ways to email from an n8n workflow: the HTTP Request node calling the Sendscape API, or the Send Email node over SMTP, plus workflow tips.',
    summary: 'HTTP Request or SMTP node.',
  },
  {
    id: 'wordpress',
    nav: 'WordPress',
    h1: 'Send email from WordPress',
    title: 'Send WordPress and WooCommerce Email | Sendscape Docs',
    description: 'Route WordPress and WooCommerce email through the Sendscape SMTP relay with any SMTP plugin, so order emails and password resets reach the inbox.',
    summary: 'Any SMTP plugin, WooCommerce included.',
  },
  {
    id: 'supabase',
    nav: 'Supabase Auth',
    h1: 'Send Supabase Auth emails',
    title: 'Custom SMTP for Supabase Auth | Sendscape Docs',
    description: 'Send Supabase Auth sign-up, magic link and password reset emails from your own domain by setting Sendscape as the custom SMTP server.',
    summary: 'Custom SMTP for auth emails.',
  },

  // ---------------------------------------------------------------------- AI
  {
    id: 'mcp',
    nav: 'MCP server',
    h1: 'MCP server',
    title: 'Sendscape MCP Server for AI Assistants | Sendscape Docs',
    description: 'Connect Claude, ChatGPT, Cursor and other MCP clients to your Sendscape account, so an AI assistant can send email, check delivery and manage contacts.',
    summary: 'Connect AI assistants to your account.',
  },
  {
    id: 'mcp-local',
    nav: 'Local MCP (files)',
    h1: 'Send local files from your AI assistant',
    title: 'Local MCP Server for File Attachments | Sendscape Docs',
    description: 'Run sendscape-mcp with npx so Claude Code, Claude Desktop or Cursor can attach files and inline images from your computer to emails sent with Sendscape.',
    summary: 'Attach files from your computer via MCP.',
  },
  {
    id: 'ai-agents',
    nav: 'AI coding agents',
    h1: 'Build with AI coding agents',
    title: 'Sendscape Skill for AI Coding Agents | Sendscape Docs',
    description: 'Install the Sendscape skill so Claude Code, Cursor and other coding agents write correct Sendscape integrations, with llms.txt docs they can read.',
    summary: 'The Sendscape skill for coding agents.',
  },

  // ----------------------------------------------------------- API Reference
  {
    id: 'http-api',
    nav: 'Introduction',
    h1: 'API Reference',
    title: 'Email API Reference | Sendscape Docs',
    description: 'The Sendscape REST API reference: base URL, Bearer API key authentication, JSON request format, response codes, rate limits and pagination.',
    summary: 'Base URL, authentication and response codes.',
  },
  {
    id: 'api-errors',
    nav: 'Errors',
    h1: 'Errors',
    title: 'API Errors and Error Codes | Sendscape Docs',
    description: 'Every error code the Sendscape email API returns, with the HTTP status, what it means and how to fix it - from validation errors to quota limits.',
    summary: 'Error codes and fixes.',
  },
  {
    id: 'api-rate-limits',
    nav: 'Rate limits',
    h1: 'Rate limits',
    title: 'API Rate Limits | Sendscape Docs',
    description: 'Sendscape API rate limits per endpoint, how they differ from daily and monthly quotas, and how to back off and retry after a 429 response.',
    summary: 'Per-endpoint limits and 429s.',
  },
  {
    id: 'api-pagination',
    nav: 'Pagination',
    h1: 'Pagination',
    title: 'Cursor Pagination | Sendscape API Docs',
    description: 'Page through Sendscape list endpoints with cursor pagination: set limit, read has_more and pass next_cursor to fetch the next page. Examples included.',
    summary: 'limit, has_more, next_cursor.',
  },
  {
    id: 'api-idempotency',
    nav: 'Idempotency',
    h1: 'Idempotency',
    title: 'Idempotency Keys for Safe Retries | Sendscape API Docs',
    description: 'Retry a send safely with an Idempotency-Key header: the same key never sends twice within 24 hours, even after a timeout or a network error.',
    summary: 'Retry without sending twice.',
  },
  {
    id: 'api-send-email',
    nav: 'Send email',
    h1: 'Send email',
    title: 'POST /v1/emails - Send Email | Sendscape API',
    description: 'Send one email to up to 50 recipients, with attachments, tags, custom headers and an optional idempotency key.',
    summary: 'POST /v1/emails',
    endpoint: ep('POST', '/v1/emails'),
  },
  {
    id: 'api-send-batch',
    nav: 'Send batch emails',
    h1: 'Send batch emails',
    title: 'POST /v1/emails/batch - Batch Send | Sendscape API',
    description: 'Send up to 100 different emails in one Sendscape API request. The batch is validated all-or-nothing and returns one result and message ID per email.',
    summary: 'POST /v1/emails/batch',
    endpoint: ep('POST', '/v1/emails/batch'),
  },
  {
    id: 'api-retrieve-email',
    nav: 'Retrieve email',
    h1: 'Retrieve email',
    title: 'GET /v1/emails/{id} - Retrieve Email | Sendscape API',
    description: 'Fetch one email by ID from the Sendscape API: its status, recipients, tags, open and click counters, and every timestamp from accepted to delivered.',
    summary: 'GET /v1/emails/{id}',
    endpoint: ep('GET', '/v1/emails/{id}'),
  },
  {
    id: 'api-list-emails',
    nav: 'List emails',
    h1: 'List emails',
    title: 'GET /v1/emails - List Emails | Sendscape API',
    description: 'List sent emails newest first, filtered by status, tag, recipient, sender and date, with cursor pagination. Full parameter and response reference.',
    summary: 'GET /v1/emails',
    endpoint: ep('GET', '/v1/emails'),
  },
  {
    id: 'api-received-emails',
    nav: 'Received emails',
    h1: 'Received emails',
    title: 'GET /v1/emails/receiving - Received Emails | Sendscape API',
    description: 'List emails received on your domains, retrieve one with its body and spam and authentication verdicts, and download its attachments over the API.',
    summary: 'GET /v1/emails/receiving',
    endpoint: ep('GET', '/v1/emails/receiving'),
  },

  // ---------------------------------------------------------- Knowledge Base
  {
    id: 'kb',
    nav: 'Overview',
    h1: 'Knowledge Base',
    title: 'Deliverability and Troubleshooting Help | Sendscape',
    description: 'Answers to common Sendscape questions about deliverability, email statuses, sending limits and quotas, plus troubleshooting guides for sending problems.',
    summary: 'Deliverability, limits and troubleshooting.',
  },
  {
    id: 'deliverability',
    nav: 'Deliverability',
    h1: 'Deliverability',
    title: 'Email Deliverability Best Practices | Sendscape Docs',
    description: 'How Sendscape protects your sender reputation with authentication and automatic suppression, and what you can do so your email lands in the inbox.',
    summary: 'Reputation, bounces, complaints and inbox placement.',
  },
  {
    id: 'suppressions',
    nav: 'Suppression list',
    h1: 'Suppression list',
    title: 'Suppression List: Bounces and Complaints | Sendscape Docs',
    description: 'Why addresses are suppressed after a hard bounce or complaint, how soft bounces differ, and how to remove an address.',
    summary: 'Hard bounces, complaints and removal.',
  },
  {
    id: 'send-statuses',
    nav: 'Email statuses',
    h1: 'Email statuses',
    title: 'Email Statuses: Accepted, Delivered, Bounced | Sendscape',
    description: 'What each Sendscape email status means - from accepted to delivered, delayed, bounced, complained, failed and rejected - and what to do about each.',
    summary: 'Every status an email can have.',
  },
  {
    id: 'quotas',
    nav: 'Limits & plans',
    h1: 'Limits and plans',
    title: 'Sending Limits, Quotas and Plans | Sendscape Docs',
    description: 'Daily and monthly sending limits on each Sendscape plan, how recipients are counted, what happens at your quota, opt-in extra emails and log retention.',
    summary: 'Daily and monthly limits per plan.',
  },
  {
    id: 'email-not-arriving',
    nav: 'Email not arriving',
    h1: 'Why didn’t my email arrive?',
    title: 'Email Not Arriving? Troubleshooting | Sendscape Docs',
    description: 'Email not arriving? Work through this checklist: send logs, statuses, suppressions, spam folders and DNS records, with the fix for each cause.',
    summary: 'A step-by-step checklist.',
  },
  {
    id: 'domain-not-verifying',
    nav: 'Domain not verifying',
    h1: 'My domain is not verifying',
    title: 'Domain Not Verifying? DNS Troubleshooting | Sendscape',
    description: 'Fix the common reasons DKIM and MAIL FROM records do not verify: proxied records, wrong names, duplicates and propagation.',
    summary: 'Common DNS mistakes and fixes.',
  },
  {
    id: 'smtp-errors',
    nav: 'SMTP errors',
    h1: 'SMTP errors',
    title: 'SMTP Error Codes and Fixes | Sendscape Docs',
    description: 'What Sendscape SMTP relay reply codes mean - 535, 454, 451 - and how to fix login, connection and TLS problems step by step.',
    summary: 'Reply codes and connection issues.',
  },
]

const BY_ID = Object.fromEntries(DOCS.map((d) => [d.id, d]))

export function doc(id) {
  return BY_ID[id] || null
}

/** The tab and group a page sits in (first match). */
export function placement(id) {
  const group = GROUPS.find((g) => g.pages.includes(id))
  return group ? { tab: group.tab, group: group.label } : { tab: 'docs', group: null }
}

/** Sidebar for a tab: groups with their page metas, missing ids dropped. */
export function sidebar(tab) {
  return GROUPS.filter((g) => g.tab === tab).map((g) => ({
    label: g.label,
    pages: g.pages.map(doc).filter(Boolean),
  }))
}

/** Reading order inside a tab, for previous / next links. */
export function sequence(tab) {
  return sidebar(tab).flatMap((g) => g.pages)
}
