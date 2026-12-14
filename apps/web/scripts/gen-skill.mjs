// Builds the downloadable Claude Skill bundle for Sendscape.
//
// Prose lives in docs-source/*.md. Every hard fact - the endpoint, request
// fields, error codes, send statuses, quotas, code samples - is substituted in
// from the same modules the /docs page renders from (src/lib/docsData.js and
// src/lib/snippets.js), so the bundle can never drift from the documentation.
//
// Outputs, both under public/ and therefore served from the site root:
//   public/skills/sendscape/**   browsable / curl-able copy
//   public/sendscape-skill.zip   the download offered on /docs
//
// Run via `npm run build` (prebuild) or directly with `node scripts/gen-skill.mjs`.

import { deflateRawSync, crc32 } from 'node:zlib'
import { mkdir, readFile, rm, writeFile } from 'node:fs/promises'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

import { advancedApiSnippets, apiSnippets, n8nSnippets, smtpSnippets, PUBLIC_API_URL, SITE_URL, SMTP_HOST } from '../src/lib/snippets.js'
import { loadPlanCatalog } from './plan-catalog.mjs'

// docsData.js renders the plan tables from src/lib/planCatalog.js, which reads
// the catalog once at evaluation - so fetch it first, then import.
await loadPlanCatalog('gen-skill')
const {
  API_ERRORS,
  API_FIELDS,
  API_KEY_PERMISSIONS,
  BATCH_REQUEST_EXAMPLE,
  BATCH_RESPONSE_EXAMPLE,
  BATCH_VALIDATION_EXAMPLE,
  EMAIL_OBJECT_EXAMPLE,
  ERROR_EXAMPLE,
  IDEMPOTENCY_EXAMPLE,
  IDEMPOTENCY_TTL_HOURS,
  LIST_EXAMPLE,
  LIST_PARAMS,
  LOG_RETENTION_DAYS,
  MARKETING_PLANS,
  MAX_ATTACHMENT_MB,
  MAX_BATCH_MESSAGES,
  MAX_HEADERS,
  MAX_RECIPIENTS_PER_MESSAGE,
  MAX_TAGS,
  MERGE_TAGS,
  PLANS,
  SANDBOX_ADDRESSES,
  SEND_STATUSES,
  SMTP_SETTINGS,
  SUCCESS_EXAMPLE,
  WEBHOOK_EVENTS,
  WEBHOOK_EXAMPLE,
  WEBHOOK_RETRY_SCHEDULE,
  WEBHOOK_VERIFY_NODE,
  WEBHOOK_VERIFY_PHP,
} = await import('../src/lib/docsData.js')
const { FREE } = await import('../src/lib/planCatalog.js')

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const SOURCE_DIR = join(ROOT, 'docs-source')
const SKILL_DIR = join(ROOT, 'public', 'skills', 'sendscape')
const ZIP_PATH = join(ROOT, 'public', 'sendscape-skill.zip')

// Source file -> path inside the bundle. SKILL.md is the entry point; the
// references are loaded on demand by the agent, so each one is self-contained.
const MANIFEST = [
  { src: 'skill.md', out: 'SKILL.md' },
  { src: 'http-api.md', out: 'references/api.md' },
  { src: 'smtp.md', out: 'references/smtp.md' },
  { src: 'n8n.md', out: 'references/integrations.md' },
  { src: 'verify-domain.md', out: 'references/domains.md' },
  { src: 'limits.md', out: 'references/limits.md' },
  { src: 'webhooks.md', out: 'references/webhooks.md' },
  { src: 'broadcasts.md', out: 'references/broadcasts.md' },
  { src: 'mcp.md', out: 'references/mcp.md' },
]

const TABLES = {
  API_FIELDS,
  API_ERRORS,
  SEND_STATUSES,
  PLANS,
  MARKETING_PLANS,
  // The tags themselves are literal {{...}}: shown as code, which the
  // unresolved-token check below skips.
  MERGE_TAGS: { ...MERGE_TAGS, rows: MERGE_TAGS.rows.map(([tag, what]) => [`\`${tag}\``, what]) },
  SMTP_SETTINGS,
  LIST_PARAMS,
  SANDBOX_ADDRESSES,
  API_KEY_PERMISSIONS,
  WEBHOOK_EVENTS,
  WEBHOOK_RETRY_SCHEDULE,
}

const CODES = {
  SUCCESS_EXAMPLE: { lang: 'http', code: SUCCESS_EXAMPLE },
  ERROR_EXAMPLE: { lang: 'http', code: ERROR_EXAMPLE },
  EMAIL_OBJECT_EXAMPLE: { lang: 'http', code: EMAIL_OBJECT_EXAMPLE },
  LIST_EXAMPLE: { lang: 'http', code: LIST_EXAMPLE },
  BATCH_REQUEST_EXAMPLE: { lang: 'http', code: BATCH_REQUEST_EXAMPLE },
  BATCH_RESPONSE_EXAMPLE: { lang: 'http', code: BATCH_RESPONSE_EXAMPLE },
  BATCH_VALIDATION_EXAMPLE: { lang: 'http', code: BATCH_VALIDATION_EXAMPLE },
  IDEMPOTENCY_EXAMPLE: { lang: 'http', code: IDEMPOTENCY_EXAMPLE },
  WEBHOOK_EXAMPLE: { lang: 'http', code: WEBHOOK_EXAMPLE },
  WEBHOOK_VERIFY_PHP: { lang: 'php', code: WEBHOOK_VERIFY_PHP },
  WEBHOOK_VERIFY_NODE: { lang: 'javascript', code: WEBHOOK_VERIFY_NODE },
}

const SNIPPETS = {
  api: apiSnippets(),
  api_advanced: advancedApiSnippets(),
  smtp: smtpSnippets(),
  n8n: n8nSnippets(),
}

const VALUES = {
  PUBLIC_API_URL,
  SMTP_HOST,
  SITE_URL,
  MAX_RECIPIENTS: String(MAX_RECIPIENTS_PER_MESSAGE),
  MAX_ATTACHMENT_MB: String(MAX_ATTACHMENT_MB),
  MAX_BATCH: String(MAX_BATCH_MESSAGES),
  MAX_HEADERS: String(MAX_HEADERS),
  MAX_TAGS: String(MAX_TAGS),
  IDEMPOTENCY_TTL_HOURS: String(IDEMPOTENCY_TTL_HOURS),
  RETENTION_FREE_DAYS: String(LOG_RETENTION_DAYS.free),
  RETENTION_PAID_DAYS: String(LOG_RETENTION_DAYS.paid),
  FREE_DOMAINS: FREE.domains,
  FREE_BROADCASTS: FREE.broadcasts,
}

// n8n and WordPress samples are field-by-field config, not runnable code.
const SNIPPET_LANGS = {
  'cURL': 'bash',
  'Node.js': 'javascript',
  'PHP': 'php',
  '.env (Laravel/Node)': 'ini',
}

function mdTable({ head, rows }) {
  const cell = (value) => String(value).replace(/\|/g, '\\|').replace(/\s*\n\s*/g, ' ')
  return [
    `| ${head.map(cell).join(' | ')} |`,
    `| ${head.map(() => '---').join(' | ')} |`,
    ...rows.map((row) => `| ${row.map(cell).join(' | ')} |`),
  ].join('\n')
}

function mdSnippets(tabs) {
  return tabs
    .map(({ label, code }) => `**${label}**\n\n\`\`\`${SNIPPET_LANGS[label] || 'text'}\n${code}\n\`\`\``)
    .join('\n\n')
}

function resolveToken(token, src) {
  const [kind, name] = token.includes(':') ? token.split(':') : [null, token]

  if (kind === 'table') {
    if (!TABLES[name]) throw new Error(`${src}: unknown table "${name}"`)
    return mdTable(TABLES[name])
  }
  if (kind === 'code') {
    if (!CODES[name]) throw new Error(`${src}: unknown code block "${name}"`)
    return `\`\`\`${CODES[name].lang}\n${CODES[name].code}\n\`\`\``
  }
  if (kind === 'snippets') {
    if (!SNIPPETS[name]) throw new Error(`${src}: unknown snippet set "${name}"`)
    return mdSnippets(SNIPPETS[name])
  }
  if (kind === null && name in VALUES) return VALUES[name]
  // {{lit:url}} -> a literal merge tag {{url}} (write it inside backticks).
  if (kind === 'lit' && /^[a-z0-9_]+$/.test(name)) return `{{${name}}}`

  throw new Error(`${src}: unknown token "{{${token}}}"`)
}

function render(markdown, src) {
  const out = markdown.replace(/\{\{([^}]+)\}\}/g, (_, token) => resolveToken(token.trim(), src))
  if (out.replace(/`[^`\n]*`/g, '').includes('{{')) throw new Error(`${src}: unresolved token left after substitution`)
  return out
}

// Minimal deflate ZIP writer. Avoids a build-time dependency for the one thing
// we need it for; timestamps are fixed so the artifact is byte-reproducible.
const DOS_TIME = 0
const DOS_DATE = 20513 // 1 January 2020
const FILE_MODE = (0o100644 << 16) >>> 0

function zip(files) {
  const local = []
  const central = []
  let offset = 0

  for (const { name, data } of files) {
    const nameBuf = Buffer.from(name, 'utf8')
    const body = deflateRawSync(data)
    const sum = crc32(data)

    const header = Buffer.alloc(30)
    header.writeUInt32LE(0x04034b50, 0)
    header.writeUInt16LE(20, 4) // version needed
    header.writeUInt16LE(0, 6) // flags
    header.writeUInt16LE(8, 8) // method: deflate
    header.writeUInt16LE(DOS_TIME, 10)
    header.writeUInt16LE(DOS_DATE, 12)
    header.writeUInt32LE(sum, 14)
    header.writeUInt32LE(body.length, 18)
    header.writeUInt32LE(data.length, 22)
    header.writeUInt16LE(nameBuf.length, 26)
    header.writeUInt16LE(0, 28) // extra field length
    local.push(header, nameBuf, body)

    const entry = Buffer.alloc(46)
    entry.writeUInt32LE(0x02014b50, 0)
    entry.writeUInt16LE(20, 4) // version made by
    entry.writeUInt16LE(20, 6) // version needed
    entry.writeUInt16LE(0, 8)
    entry.writeUInt16LE(8, 10)
    entry.writeUInt16LE(DOS_TIME, 12)
    entry.writeUInt16LE(DOS_DATE, 14)
    entry.writeUInt32LE(sum, 16)
    entry.writeUInt32LE(body.length, 20)
    entry.writeUInt32LE(data.length, 24)
    entry.writeUInt16LE(nameBuf.length, 28)
    entry.writeUInt16LE(0, 30) // extra
    entry.writeUInt16LE(0, 32) // comment
    entry.writeUInt16LE(0, 34) // disk number start
    entry.writeUInt16LE(0, 36) // internal attributes
    entry.writeUInt32LE(FILE_MODE, 38) // external attributes
    entry.writeUInt32LE(offset, 42)
    central.push(entry, nameBuf)

    offset += header.length + nameBuf.length + body.length
  }

  const centralBuf = Buffer.concat(central)
  const end = Buffer.alloc(22)
  end.writeUInt32LE(0x06054b50, 0)
  end.writeUInt16LE(0, 4) // this disk
  end.writeUInt16LE(0, 6) // disk with central directory
  end.writeUInt16LE(files.length, 8)
  end.writeUInt16LE(files.length, 10)
  end.writeUInt32LE(centralBuf.length, 12)
  end.writeUInt32LE(offset, 16)
  end.writeUInt16LE(0, 20) // comment length

  return Buffer.concat([Buffer.concat(local), centralBuf, end])
}

const BANNER = '<!-- Generated by scripts/gen-skill.mjs from docs-source/. Do not edit by hand. -->\n\n'

const files = []
for (const { src, out } of MANIFEST) {
  const raw = await readFile(join(SOURCE_DIR, src), 'utf8')
  // SKILL.md must open with its YAML frontmatter, so it gets no banner.
  const body = (out === 'SKILL.md' ? '' : BANNER) + render(raw, src)
  files.push({ name: `sendscape/${out}`, data: Buffer.from(body, 'utf8') })
}

await rm(SKILL_DIR, { recursive: true, force: true })
for (const { name, data } of files) {
  const target = join(SKILL_DIR, name.replace(/^sendscape\//, ''))
  await mkdir(dirname(target), { recursive: true })
  await writeFile(target, data)
}

const archive = zip(files)
await writeFile(ZIP_PATH, archive)

console.log(`gen-skill: ${files.length} files -> public/skills/sendscape/`)
console.log(`gen-skill: public/sendscape-skill.zip (${(archive.length / 1024).toFixed(1)} kB)`)
