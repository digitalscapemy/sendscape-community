import { PUBLIC_API_URL } from '../../lib/snippets'
import { MAX_ATTACHMENT_MB } from '../../lib/docsData'
import { Callout, Code, DocLink, DocTable, H2, P, Snippet } from '../ui'

function attachmentSnippets(fromDomain) {
  const endpoint = `${PUBLIC_API_URL}/v1/emails`
  const node = `import { readFile } from "node:fs/promises"

const pdf = await readFile("./invoice-42.pdf")

await fetch("${endpoint}", {
  method: "POST",
  headers: {
    Authorization: "Bearer YOUR_API_KEY",
    "Content-Type": "application/json",
  },
  body: JSON.stringify({
    from: "Acme <billing@${fromDomain}>",
    to: ["customer@example.com"],
    subject: "Invoice 42",
    text: "Your invoice is attached.",
    attachments: [{
      filename: "invoice-42.pdf",
      content: pdf.toString("base64"),
      content_type: "application/pdf",
    }],
  }),
})`

  const php = `$ch = curl_init("${endpoint}");
curl_setopt_array($ch, [
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_POST => true,
  CURLOPT_HTTPHEADER => [
    "Authorization: Bearer YOUR_API_KEY",
    "Content-Type: application/json",
  ],
  CURLOPT_POSTFIELDS => json_encode([
    "from" => "Acme <billing@${fromDomain}>",
    "to" => ["customer@example.com"],
    "subject" => "Invoice 42",
    "text" => "Your invoice is attached.",
    "attachments" => [[
      "filename" => "invoice-42.pdf",
      "content" => base64_encode(file_get_contents("invoice-42.pdf")),
      "content_type" => "application/pdf",
    ]],
  ]),
]);
echo curl_exec($ch);`

  return [
    { label: 'Node.js', code: node },
    { label: 'PHP', code: php },
  ]
}

export default function Attachments({ fromDomain }) {
  return (
    <>
      <P>
        Add files to an email with the <Code>attachments</Code> array on{' '}
        <DocLink to="api-send-email">POST /v1/emails</DocLink>. Each file is an object with its name and either a{' '}
        <Code>path</Code> (a public URL Sendscape downloads at send time) or its <Code>content</Code> encoded as base64.
      </P>

      <H2 id="from-a-url">From a URL</H2>
      <P>
        If the file is already online - an invoice in your storage bucket, a PDF on your site - pass its URL as{' '}
        <Code>path</Code>. Sendscape downloads it once while sending, attaches it, and keeps nothing.
      </P>
      <Snippet
        label="JSON"
        code={`{
  "from": "Acme <billing@${fromDomain}>",
  "to": ["customer@example.com"],
  "subject": "Invoice 42",
  "text": "Your invoice is attached.",
  "attachments": [{
    "filename": "invoice-42.pdf",
    "path": "https://files.acme.com/invoices/42.pdf"
  }]
}`}
      />
      <P>
        The URL must be <Code>https</Code> on port 443 or 8443 and resolve to a public address; it may redirect up to 3
        times. Use a direct file link or a short-lived signed URL. A Google Drive or Dropbox share link is a web page, not
        the file, so the recipient would get HTML instead of your PDF. <Code>content_type</Code> is taken from the
        download when you leave it out.
      </P>

      <H2 id="from-base64">From base64</H2>
      <Snippet tabs={attachmentSnippets(fromDomain)} />

      <H2 id="attachment-fields">Attachment fields</H2>
      <DocTable
        head={['Field', 'Required', 'Notes']}
        rows={[
          ['filename', 'Yes', 'The name the recipient sees, up to 255 characters. Its extension decides whether the file is allowed.'],
          ['path', 'One of path, content or upload_id', 'A public https URL of the file. Downloaded once at send time, never stored.'],
          ['content', 'One of path, content or upload_id', 'The file bytes as standard base64. Must decode cleanly and not be empty.'],
          ['upload_id', 'One of path, content or upload_id', 'A file uploaded through the MCP server (see From an AI assistant).'],
          ['content_type', 'No', 'A media type such as application/pdf or image/png, up to 78 characters.'],
          ['content_id', 'No', 'Set this to embed the file inline and reference it from the HTML with cid:. Up to 78 characters, no spaces or angle brackets.'],
        ]}
      />

      <H2 id="inline-images">Inline images</H2>
      <P>
        To show an image inside the HTML body instead of as a download, give it a <Code>content_id</Code> and point an{' '}
        <Code>{'<img>'}</Code> at <Code>cid:</Code> plus that id:
      </P>
      <Snippet
        label="JSON"
        code={`{
  "from": "Acme <hello@${fromDomain}>",
  "to": ["customer@example.com"],
  "subject": "Welcome to Acme",
  "html": "<img src=\\"cid:logo\\" alt=\\"Acme\\" width=\\"120\\"><p>Thanks for signing up.</p>",
  "attachments": [{
    "filename": "logo.png",
    "content": "iVBORw0KGgoAAAANSUhEUgAA...",
    "content_type": "image/png",
    "content_id": "logo"
  }]
}`}
      />
      <P>
        An inline image can come from <Code>path</Code> too. Inline images still count toward the attachment limits
        below.
      </P>

      <H2 id="from-an-ai-assistant">From an AI assistant</H2>
      <P>
        A file you drop into a ChatGPT or Claude chat does not reach an MCP tool on its own, so the{' '}
        <DocLink to="mcp">hosted MCP server</DocLink> puts it on Sendscape first:
      </P>
      <DocTable
        head={['Client', 'How the file gets there']}
        rows={[
          ['ChatGPT', 'The assistant passes the attached file to send_email (files) or upload_from_url (file) directly.'],
          ['Claude, other clients', 'The assistant calls create_upload and gives you a one-time upload link. You pick the file, then tell the assistant it is done. An assistant that can run commands uploads it itself.'],
          ['Claude Code, Cursor', 'Either of the above, or the local MCP server below.'],
        ]}
      />
      <P>
        An upload is an email attachment only. It is kept for 7 days and sent with{' '}
        <Code>attachments[].upload_id</Code>. Each file can be up to {MAX_ATTACHMENT_MB} MB, and an email carries up to{' '}
        {MAX_ATTACHMENT_MB} MB of attachments in total. Your not-yet-expired uploads are capped at 100 MB per account;
        there is no plan to buy for more. When the cap is reached, new uploads are refused until older ones expire.
        Nothing is hosted: for an image in the email body, use an inline <Code>cid:</Code> image (below) or a public
        https URL you host yourself.
      </P>
      <Snippet
        label="JSON"
        code={`"attachments": [
  { "filename": "invoice-42.pdf", "upload_id": "01jc9x7k2m4n5p6q7r8s9t0v1w" }
]`}
      />
      <P>
        For files on your own computer, the <DocLink to="mcp-local">local MCP server</DocLink> (
        <Code>npx -y sendscape-mcp</Code>) in Claude Code, Claude Desktop or Cursor adds a <Code>localPath</Code> field:
        it reads the file, encodes it and sends it here as <Code>content</Code>.
      </P>
      <Snippet
        label="JSON"
        code={`"attachments": [
  { "localPath": "/Users/me/Desktop/invoice-42.pdf" },
  { "localPath": "/Users/me/Pictures/logo.png", "content_id": "logo" }
]`}
      />

      <H2 id="body-images">Images in the body</H2>
      <P>
        There are two ways to put an image in an email body. Attach it with a <Code>content_id</Code> and reference it as{' '}
        <Code>{'<img src="cid:...">'}</Code> (see Inline images above), which shows without loading remote content. Or
        point a plain <Code>{'<img src="https://...">'}</Code> at an image you host - your website, a CDN, or a public
        S3 / Cloudflare R2 bucket. Use a direct image URL that opens the image itself in a browser, not a share page.
        Sendscape does not host images for you.
      </P>

      <H2 id="limits">Limits</H2>
      <P>
        A message can carry up to 10 attachments, {MAX_ATTACHMENT_MB} MB in total after decoding. Base64 makes the
        request about a third larger than the files themselves, so {MAX_ATTACHMENT_MB} MB of files is roughly 13.5 MB of
        JSON.
      </P>
      <DocTable
        head={['Error', 'When']}
        rows={[
          ['invalid_attachment', 'A file has empty content or content that is not valid base64, or a malformed content_type or content_id.'],
          ['attachments_too_large', `The decoded files add up to more than ${MAX_ATTACHMENT_MB} MB.`],
          ['attachment_type_not_allowed', 'The filename has a blocked extension (see below).'],
          ['attachment_fetch_failed', 'A path could not be downloaded: not https, a private address, an error status, an empty file, a timeout (15 s) or too many redirects.'],
        ]}
      />
      <P>
        A missing <Code>filename</Code>, not exactly one of <Code>path</Code>, <Code>content</Code> and <Code>upload_id</Code>, or more than 10 files, fails as an ordinary field
        validation error with per-field <Code>errors</Code>. See <DocLink to="api-errors">Errors</DocLink>.
      </P>

      <H2 id="blocked-file-types">Blocked file types</H2>
      <P>
        Executables, installers, scripts and shortcuts are refused by their file extension, whatever{' '}
        <Code>content_type</Code> says - for example <Code>.exe</Code>, <Code>.msi</Code>, <Code>.bat</Code>,{' '}
        <Code>.cmd</Code>, <Code>.scr</Code>, <Code>.js</Code>, <Code>.vbs</Code>, <Code>.ps1</Code>,{' '}
        <Code>.sh</Code>, <Code>.jar</Code>, <Code>.apk</Code>, <Code>.dmg</Code>, <Code>.iso</Code> and{' '}
        <Code>.lnk</Code>. Mailbox providers block or quarantine these anyway, and they are the most common way malware
        travels by email. Share them with a download link instead.
      </P>

      <H2 id="batch">Not available on batch sends</H2>
      <P>
        The <DocLink to="batch-sending">batch endpoint</DocLink> does not accept attachments - a message with an{' '}
        <Code>attachments</Code> key, even an empty one, fails the batch with{' '}
        <Code>attachments_not_allowed_in_batch</Code>. Send emails with files one at a time on{' '}
        <Code>POST /v1/emails</Code>.
      </P>

      <H2 id="smtp">Attachments over SMTP</H2>
      <P>
        Over the <DocLink to="smtp">SMTP relay</DocLink> there is no <Code>attachments</Code> field - attach files the
        way your mail library normally does (Nodemailer&apos;s <Code>attachments</Code>, Laravel&apos;s{' '}
        <Code>attach()</Code>, PHPMailer&apos;s <Code>addAttachment()</Code>) and they travel as ordinary MIME parts of
        the message.
      </P>

      <Callout type="note">
        Sendscape does not keep attachment content that arrived as base64 or was downloaded from a path. Once the
        message is handed to the mail servers, the file bytes are gone - keep your own copy if you need to resend.
        Files uploaded through the MCP server are the exception: attachments are deleted after 7 days, images stay
        until you close the account.
      </Callout>
    </>
  )
}
