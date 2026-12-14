import { PUBLIC_API_URL, SANDBOX_DOMAIN, localMcpSnippets } from '../../lib/snippets'
import { Callout, Code, DocLink, DocTable, H2, P, Snippet, UL } from '../ui'

const INSTALL = localMcpSnippets()

const ASK = `Send ~/Desktop/invoice-1042.pdf to ali@example.com
from billing@acme.com, subject "Your invoice", and put
~/Pictures/logo.png at the top of the email.`

const CALL = `{
  "from": "billing@acme.com",
  "to": "ali@example.com",
  "subject": "Your invoice",
  "html": "<img src=\\"cid:logo\\" width=\\"120\\"><p>Hi Ali, your invoice is attached.</p>",
  "attachments": [
    { "localPath": "/Users/me/Desktop/invoice-1042.pdf" },
    { "localPath": "/Users/me/Pictures/logo.png", "content_id": "logo" }
  ]
}`

const ENV = {
  head: ['Variable', 'Required', 'What it does'],
  rows: [
    [<Code key="k">SENDSCAPE_API_KEY</Code>, 'Yes', 'Your API key (ss_...). A sending-only key can send; reading emails needs full access.'],
    [<Code key="f">SENDSCAPE_FROM</Code>, 'No', 'Default from address when the assistant does not give one.'],
    [<Code key="r">SENDSCAPE_REPLY_TO</Code>, 'No', 'Default reply-to address.'],
    [<Code key="d">SENDSCAPE_ALLOWED_DIRS</Code>, 'Recommended', 'Comma-separated folders the server may read attachments from, e.g. /Users/me/Desktop,/Users/me/Documents. Unset means only files inside the folder the server was started in - and none at all when that folder is your home folder or the filesystem root, which is where Claude Desktop usually starts it.'],
    [<Code key="u">SENDSCAPE_API_URL</Code>, 'No', `Defaults to ${PUBLIC_API_URL}.`],
  ],
}

const TOOLS = {
  head: ['Tool', 'What it does'],
  rows: [
    [<Code key="1">send_email</Code>, 'One email, with attachments from localPath, an https url or base64 content.'],
    [<Code key="2">send_batch_emails</Code>, 'Up to 100 emails in one call (no attachments).'],
    [<Code key="3">get_email</Code>, 'Status and details of one email.'],
    [<Code key="4">list_emails</Code>, 'Sent emails with filters (status, tag, to, from, since, until).'],
    [<Code key="5">send_event</Code>, 'Trigger an automation for a contact.'],
  ],
}

export default function McpLocal() {
  return (
    <>
      <P>
        The <DocLink to="mcp">hosted MCP server</DocLink> runs on our side, so it cannot see files on your computer.
        <Code>sendscape-mcp</Code> is a small server you run locally with <Code>npx</Code>. Your assistant gives it a
        file path, the server reads the file and sends it through the <DocLink to="http-api">HTTP API</DocLink>. Nothing
        is stored on Sendscape: files go straight into the email.
      </P>
      <Callout>
        Use it with clients that can start a local command: Claude Code, Claude Desktop, Cursor, VS Code, Windsurf. In
        Claude.ai on the web and in ChatGPT, use the hosted server and attach files by public https URL.
      </Callout>

      <H2 id="install">Install</H2>
      <P>
        Create an API key under API Keys in the dashboard, then add the server. It needs Node.js 20 or newer. Set{' '}
        <Code>SENDSCAPE_ALLOWED_DIRS</Code> to the folders your attachments live in (see{' '}
        <DocLink to="mcp-local" hash="config">Configuration</DocLink>); in Claude Code add{' '}
        <Code>-e SENDSCAPE_ALLOWED_DIRS=...</Code> the same way.
      </P>
      <Snippet tabs={INSTALL} />

      <H2 id="attachments">Send files and images</H2>
      <P>Ask in plain words:</P>
      <Snippet code={ASK} label="Prompt" />
      <P>The assistant calls send_email like this:</P>
      <Snippet code={CALL} label="JSON" />
      <UL>
        <li>
          Each attachment takes exactly one of <Code>localPath</Code>, <Code>url</Code> (https) or <Code>content</Code>{' '}
          (base64). The filename and type come from the file when you leave them out.
        </li>
        <li>
          Add <Code>content_id</Code> to show an image inside the email and reference it as{' '}
          <Code>{'<img src="cid:ID">'}</Code>. No image hosting needed.
        </li>
        <li>
          Up to 10 files and 10 MiB in total. Executables and scripts (.exe, .js, .sh, ...) are refused. The server
          checks this before sending anything.
        </li>
      </UL>

      <H2 id="config">Configuration</H2>
      <DocTable {...ENV} />

      <H2 id="tools">Tools</H2>
      <DocTable {...TOOLS} />

      <H2 id="safety">Privacy</H2>
      <UL>
        <li>
          The server only reads a file when the assistant names it in an attachment, and only from the folders in{' '}
          <Code>SENDSCAPE_ALLOWED_DIRS</Code>. Without it, only files under the folder the server started in can be
          sent, so set it to send files from anywhere else (Claude Desktop in particular). Symlinks are resolved before
          the check.
        </li>
        <li>
          Key and credential files are always refused, even inside an allowed folder: <Code>.ssh</Code>,{' '}
          <Code>.aws</Code>, <Code>.env</Code> files, private keys (<Code>id_rsa</Code>, <Code>*.pem</Code>,{' '}
          <Code>*.key</Code>, ...) and similar.
        </li>
        <li>File contents never go back to the assistant, only the name and size.</li>
        <li>Every send follows the same rules as the API: verified domains, suppressions, quotas.</li>
      </UL>
      <P>
        To test without emailing anyone, send to <Code>{`delivered@${SANDBOX_DOMAIN}`}</Code>.
      </P>
    </>
  )
}
