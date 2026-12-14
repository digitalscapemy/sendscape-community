// scripts/gen-skill.mjs imports this module from plain Node to build the AI
// skill bundle, where import.meta.env does not exist. Falling back to
// process.env means the generated bundle picks up the same VITE_* build args
// the Dockerfile passes to `vite build`, instead of silently reverting to the
// defaults below and disagreeing with the UI.
const env = import.meta.env ?? (typeof process === 'undefined' ? {} : process.env)

// Public API endpoint shown in quickstart snippets. Override per-env with
// VITE_PUBLIC_API_URL; defaults to the production host.
export const PUBLIC_API_URL = env.VITE_PUBLIC_API_URL || 'https://api.sendscape.ai'

// Default SMTP host shown in quickstart snippets.
export const SMTP_HOST = env.VITE_SMTP_HOST || 'smtp.sendscape.ai'

// Public site origin. Used for absolute links that have to work outside the
// app - the docs URL and skill download baked into the Claude Skill bundle.
export const SITE_URL = env.VITE_SITE_URL || 'https://sendscape.ai'

// Derived from the site's host unless set: a self-hosted instance at
// https://mail.example.com gets support@mail.example.com and so on. The
// backend derives the same values from FRONTEND_URL (config/brand.php).
const SITE_HOST = (() => {
  try {
    return new URL(SITE_URL).host
  } catch {
    return 'localhost'
  }
})()
export const SUPPORT_EMAIL = env.VITE_SUPPORT_EMAIL || `support@${SITE_HOST}`
// Reserved test domain: delivered@, bounced@, complained@, suppressed@.
export const SANDBOX_DOMAIN = env.VITE_SANDBOX_DOMAIN || `sandbox.${SITE_HOST}`
// Accepted as a sender only for sandbox-only messages.
export const SANDBOX_FROM = env.VITE_SANDBOX_FROM || `onboarding@${SITE_HOST}`

// Remote MCP server endpoint.
export const MCP_URL = `${PUBLIC_API_URL}/mcp`

/**
 * Connect snippets for the remote MCP server, one per client. Shared by the
 * MCP docs page and the landing page so the two never drift.
 */
export function mcpSnippets({ apiKey = 'YOUR_API_KEY' } = {}) {
  return [
    {
      label: 'Claude',
      code: `claude.ai > Settings > Connectors > Add custom connector
Name: Sendscape
URL:  ${MCP_URL}`,
    },
    {
      label: 'ChatGPT',
      code: `ChatGPT > Settings > Connectors (developer mode) > Create
URL:            ${MCP_URL}
Authentication: OAuth`,
    },
    {
      label: 'Claude Code',
      code: `claude mcp add --transport http sendscape ${MCP_URL}

# or with an API key instead of signing in:
claude mcp add --transport http sendscape ${MCP_URL} \\
  --header "Authorization: Bearer ${apiKey}"`,
    },
    {
      label: 'Cursor',
      code: `// ~/.cursor/mcp.json
{
  "mcpServers": {
    "sendscape": { "url": "${MCP_URL}" }
  }
}`,
    },
  ]
}

/**
 * The local stdio server (npm `sendscape-mcp`) - for sending files from the
 * user's own computer, which the hosted server above cannot read.
 */
export const LOCAL_MCP_PACKAGE = 'sendscape-mcp'

export function localMcpSnippets({ apiKey = 'ss_xxxxxxxxx', from = 'Acme <hello@acme.com>' } = {}) {
  return [
    {
      label: 'Claude Code',
      code: `claude mcp add sendscape \\
  -e SENDSCAPE_API_KEY=${apiKey} \\
  -e SENDSCAPE_FROM="${from}" \\
  -- npx -y ${LOCAL_MCP_PACKAGE}`,
    },
    {
      label: 'Claude Desktop / Cursor',
      code: `{
  "mcpServers": {
    "sendscape": {
      "command": "npx",
      "args": ["-y", "${LOCAL_MCP_PACKAGE}"],
      "env": {
        "SENDSCAPE_API_KEY": "${apiKey}",
        "SENDSCAPE_FROM": "${from}",
        "SENDSCAPE_ALLOWED_DIRS": "/Users/me/Desktop,/Users/me/Documents"
      }
    }
  }
}`,
    },
  ]
}

/**
 * Build HTTP-API send snippets (curl / Node / PHP) using the user's real key
 * and verified sending domain where available.
 */
export function apiSnippets({ apiKey = 'YOUR_API_KEY', fromDomain = 'yourdomain.com' } = {}) {
  const endpoint = `${PUBLIC_API_URL}/v1/emails`
  const from = `hello@${fromDomain}`

  const curl = `curl -X POST ${endpoint} \\
  -H "Authorization: Bearer ${apiKey}" \\
  -H "Content-Type: application/json" \\
  -d '{
    "from": "${from}",
    "to": ["recipient@example.com"],
    "subject": "Hello from Sendscape",
    "html": "<p>It works!</p>"
  }'`

  const node = `const res = await fetch("${endpoint}", {
  method: "POST",
  headers: {
    Authorization: "Bearer ${apiKey}",
    "Content-Type": "application/json",
  },
  body: JSON.stringify({
    from: "${from}",
    to: ["recipient@example.com"],
    subject: "Hello from Sendscape",
    html: "<p>It works!</p>",
  }),
})
console.log(await res.json())`

  const php = `$ch = curl_init("${endpoint}");
curl_setopt_array($ch, [
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_POST => true,
  CURLOPT_HTTPHEADER => [
    "Authorization: Bearer ${apiKey}",
    "Content-Type: application/json",
  ],
  CURLOPT_POSTFIELDS => json_encode([
    "from" => "${from}",
    "to" => ["recipient@example.com"],
    "subject" => "Hello from Sendscape",
    "html" => "<p>It works!</p>",
  ]),
]);
echo curl_exec($ch);`

  return [
    { label: 'cURL', code: curl },
    { label: 'Node.js', code: node },
    { label: 'PHP', code: php },
  ]
}

/**
 * The advanced send: cc/bcc, reply-to list, custom headers, tags, an inline
 * attachment and an Idempotency-Key. Same key and domain plumbing as apiSnippets.
 */
export function advancedApiSnippets({ apiKey = 'YOUR_API_KEY', fromDomain = 'yourdomain.com' } = {}) {
  const endpoint = `${PUBLIC_API_URL}/v1/emails`
  const from = `Acme <billing@${fromDomain}>`

  const curl = `curl -X POST ${endpoint} \\
  -H "Authorization: Bearer ${apiKey}" \\
  -H "Content-Type: application/json" \\
  -H "Idempotency-Key: order-42-receipt" \\
  -d '{
    "from": "${from}",
    "to": ["customer@example.com"],
    "cc": ["accounts@example.com"],
    "bcc": "archive@${fromDomain}",
    "reply_to": ["support@${fromDomain}"],
    "subject": "Receipt for order 42",
    "html": "<p>Thanks! <img src=\\"cid:logo\\"></p>",
    "headers": { "X-Entity-Ref-ID": "order-42" },
    "tags": [{ "name": "category", "value": "receipt" }],
    "attachments": [{ "filename": "logo.png", "content": "iVBORw0KGgo...", "content_type": "image/png", "content_id": "logo" }]
  }'`

  const node = `const res = await fetch("${endpoint}", {
  method: "POST",
  headers: {
    Authorization: "Bearer ${apiKey}",
    "Content-Type": "application/json",
    "Idempotency-Key": "order-42-receipt",
  },
  body: JSON.stringify({
    from: "${from}",
    to: ["customer@example.com"],
    cc: ["accounts@example.com"],
    bcc: "archive@${fromDomain}",
    reply_to: ["support@${fromDomain}"],
    subject: "Receipt for order 42",
    html: '<p>Thanks! <img src="cid:logo"></p>',
    headers: { "X-Entity-Ref-ID": "order-42" },
    tags: [{ name: "category", value: "receipt" }],
    attachments: [{
      filename: "invoice.pdf",
      content: pdfBuffer.toString("base64"),
      content_type: "application/pdf",
    }],
  }),
})
console.log(await res.json())`

  return [
    { label: 'cURL', code: curl },
    { label: 'Node.js', code: node },
  ]
}

/**
 * Build n8n setup guides (HTTP Request node + Send Email/SMTP node). n8n config
 * is field-based, so these are copy-reference field values, not runnable code.
 */
export function n8nSnippets({ apiKey = 'YOUR_API_KEY', fromDomain = 'yourdomain.com', username = 'YOUR_SMTP_USERNAME', host = SMTP_HOST } = {}) {
  const endpoint = `${PUBLIC_API_URL}/v1/emails`
  const from = `hello@${fromDomain}`

  const httpNode = `n8n → "HTTP Request" node
─────────────────────────────────
Method:          POST
URL:             ${endpoint}
Authentication:  Generic Credential → Header Auth
  • Name:        Authorization
  • Value:       Bearer ${apiKey}
Send Body:       ON   (Body Content Type: JSON)
Specify Body:    Using JSON

JSON body:
{
  "from": "${from}",
  "to": ["recipient@example.com"],
  "subject": "Hello from n8n",
  "html": "<p>Sent from an n8n workflow.</p>"
}`

  const smtpNode = `n8n → "Send Email" node (SMTP)
─────────────────────────────────
Create an SMTP credential:
  • Host:        ${host}
  • Port:        587
  • SSL/TLS:     STARTTLS (secure: off, port 587)
  • User:        ${username}
  • Password:    (shown once when you create the credential)

In the node:
  • From Email:  ${from}   (must be a verified domain)
  • To Email:    recipient@example.com
  • Subject:     Hello from n8n
  • HTML:        <p>Sent from an n8n workflow.</p>`

  return [
    { label: 'HTTP Request node', code: httpNode },
    { label: 'Send Email (SMTP) node', code: smtpNode },
  ]
}

/**
 * Build SMTP usage snippets (env-style + Laravel) for the drop-in path.
 */
export function smtpSnippets({ username = 'YOUR_SMTP_USERNAME', host = SMTP_HOST } = {}) {
  const env = `MAIL_MAILER=smtp
MAIL_HOST=${host}
MAIL_PORT=587
MAIL_USERNAME=${username}
MAIL_PASSWORD=••••••••   # shown once when you create the credential
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS=hello@yourdomain.com`

  const wordpress = `Host:        ${host}
Port:        587  (STARTTLS / TLS)
Username:    ${username}
Password:    (shown once on creation)
Encryption:  TLS
From:        hello@yourdomain.com  (must be a verified domain)`

  return [
    { label: '.env (Laravel/Node)', code: env },
    { label: 'WordPress / generic', code: wordpress },
  ]
}
