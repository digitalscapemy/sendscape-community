import { Code2, Paperclip, Webhook } from 'lucide-react'
import { PUBLIC_API_URL, SMTP_HOST } from '../../lib/snippets'
import { Callout, Card, CardGroup, Code, DocLink, H2, P, Snippet, Strong, UL } from '../ui'

export default function SendWithNode({ fromDomain, smtpUsername }) {
  const from = `Acme <hello@${fromDomain}>`

  const fetchCode = `// send.mjs - run with: node --env-file=.env send.mjs
const res = await fetch("${PUBLIC_API_URL}/v1/emails", {
  method: "POST",
  headers: {
    Authorization: \`Bearer \${process.env.SENDSCAPE_API_KEY}\`,
    "Content-Type": "application/json",
  },
  body: JSON.stringify({
    from: "${from}",
    to: ["recipient@example.com"],
    subject: "Hello from Node.js",
    html: "<p>It works!</p>",
    text: "It works!",
  }),
})

const body = await res.json()
if (!res.ok) throw new Error(\`\${res.status}: \${body.message}\`)
console.log("accepted as", body.id)`

  const envCode = `SENDSCAPE_API_KEY=ss_YOUR_API_KEY`

  const nodemailerCode = `import nodemailer from "nodemailer"

const transporter = nodemailer.createTransport({
  host: "${SMTP_HOST}",
  port: 587,
  secure: false, // port 587 upgrades with STARTTLS
  requireTLS: true,
  auth: {
    user: process.env.SENDSCAPE_SMTP_USER,
    pass: process.env.SENDSCAPE_SMTP_PASS,
  },
})

await transporter.sendMail({
  from: "${from}",
  to: "recipient@example.com",
  subject: "Hello from Node.js",
  html: "<p>It works!</p>",
  text: "It works!",
})`

  const smtpEnv = `SENDSCAPE_SMTP_USER=${smtpUsername}
SENDSCAPE_SMTP_PASS=YOUR_SMTP_PASSWORD`

  return (
    <>
      <H2 id="prerequisites">Prerequisites</H2>
      <UL>
        <li>
          A <DocLink to="verify-domain">verified domain</DocLink> to send from.
        </li>
        <li>
          An <DocLink to="api-keys">API key</DocLink> - or, for Nodemailer, an SMTP credential from{' '}
          <Strong>Developers &gt; SMTP</Strong>.
        </li>
        <li>Node.js 18 or later, which ships with <Code>fetch</Code>.</li>
      </UL>

      <H2 id="send-with-fetch">Send with fetch</H2>
      <P>
        One request to <Code>POST /v1/emails</Code> sends the message. Keep the key in an environment variable and only
        call the API from server code.
      </P>
      <Snippet
        tabs={[
          { label: 'send.mjs', code: fetchCode },
          { label: '.env', code: envCode },
        ]}
      />
      <P>
        A <Code>202</Code> response carries the email&apos;s <Code>id</Code>. Errors come back with a{' '}
        <Code>message</Code> and, for send refusals such as <Code>domain_not_verified</Code>, an <Code>error</Code> code
        - see <DocLink to="api-errors">Errors</DocLink>.
      </P>

      <Callout type="tip">
        Retrying after a timeout? Add an <Code>Idempotency-Key</Code> header unique to the send, such as{' '}
        <Code>order-42-receipt</Code>, and a repeat request returns the first response instead of sending twice. See{' '}
        <DocLink to="api-idempotency">Idempotency</DocLink>.
      </Callout>

      <H2 id="send-with-nodemailer">Send with Nodemailer over SMTP</H2>
      <P>
        If your app already uses Nodemailer, point its SMTP transport at the relay instead. Install it with{' '}
        <Code>npm install nodemailer</Code>.
      </P>
      <Snippet
        tabs={[
          { label: 'send.mjs', code: nodemailerCode },
          { label: '.env', code: smtpEnv },
        ]}
      />
      <P>
        The SMTP password is shown once when you create the credential. Full connection settings are on the{' '}
        <DocLink to="smtp">SMTP relay</DocLink> page.
      </P>

      <H2 id="next-steps">Next steps</H2>
      <CardGroup cols={3}>
        <Card title="Attachments" to="attachments" icon={Paperclip}>
          Files and inline images.
        </Card>
        <Card title="Webhooks" to="webhooks" icon={Webhook}>
          Delivery events, signed.
        </Card>
        <Card title="Send email" to="api-send-email" icon={Code2}>
          Every request field.
        </Card>
      </CardGroup>
    </>
  )
}
