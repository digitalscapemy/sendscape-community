import { Code2, Paperclip, Webhook } from 'lucide-react'
import { PUBLIC_API_URL } from '../../lib/snippets'
import { Callout, Card, CardGroup, Code, DocLink, H2, P, Snippet, UL } from '../ui'

export default function SendWithNext({ fromDomain }) {
  const from = `Acme <hello@${fromDomain}>`

  const helper = `// lib/sendscape.js - server-only helper
export async function sendEmail(message) {
  const res = await fetch("${PUBLIC_API_URL}/v1/emails", {
    method: "POST",
    headers: {
      Authorization: \`Bearer \${process.env.SENDSCAPE_API_KEY}\`,
      "Content-Type": "application/json",
    },
    body: JSON.stringify({ from: "${from}", ...message }),
    cache: "no-store",
  })

  const body = await res.json()
  if (!res.ok) throw new Error(\`\${res.status}: \${body.message}\`)
  return body // { id, message_id, status: "accepted" }
}`

  const route = `// app/api/send/route.js
import { sendEmail } from "@/lib/sendscape"

export async function POST(request) {
  const { email } = await request.json()

  try {
    const { id } = await sendEmail({
      to: [email],
      subject: "Welcome to Acme",
      html: "<p>Thanks for signing up.</p>",
    })
    return Response.json({ id })
  } catch (err) {
    return Response.json({ error: err.message }, { status: 502 })
  }
}`

  const action = `// app/actions.js
"use server"

import { sendEmail } from "@/lib/sendscape"

export async function subscribe(formData) {
  await sendEmail({
    to: [formData.get("email")],
    subject: "You're on the list",
    html: "<p>Thanks for subscribing.</p>",
  })
}`

  const form = `// app/page.js
import { subscribe } from "./actions"

export default function Page() {
  return (
    <form action={subscribe}>
      <input name="email" type="email" required />
      <button type="submit">Subscribe</button>
    </form>
  )
}`

  return (
    <>
      <H2 id="prerequisites">Prerequisites</H2>
      <UL>
        <li>
          A <DocLink to="verify-domain">verified domain</DocLink> to send from.
        </li>
        <li>
          An <DocLink to="api-keys">API key</DocLink>, saved in <Code>.env.local</Code> as{' '}
          <Code>SENDSCAPE_API_KEY=ss_...</Code>.
        </li>
        <li>A Next.js app using the App Router.</li>
      </UL>

      <Callout type="warning">
        Never prefix the key with <Code>NEXT_PUBLIC_</Code> - that bundles it into client JavaScript for every visitor
        to read. Send only from server code: Route Handlers, Server Actions or your own backend.
      </Callout>

      <H2 id="create-a-helper">Create a helper</H2>
      <P>
        One small function wraps <Code>POST /v1/emails</Code> so every route sends the same way. It uses the{' '}
        <Code>fetch</Code> built into Next.js - no package to install.
      </P>
      <Snippet code={helper} label="lib/sendscape.js" />

      <H2 id="route-handler">Send from a Route Handler</H2>
      <P>
        Call it from <Code>app/api/send/route.js</Code> when your client code or another service needs an HTTP
        endpoint.
      </P>
      <Snippet code={route} label="app/api/send/route.js" />

      <H2 id="server-action">Send from a Server Action</H2>
      <P>For forms, a Server Action skips the API route entirely - the function runs on the server when the form submits.</P>
      <Snippet
        tabs={[
          { label: 'app/actions.js', code: action },
          { label: 'app/page.js', code: form },
        ]}
      />

      <P>
        Deploying to Vercel or another host? Add <Code>SENDSCAPE_API_KEY</Code> to the project&apos;s environment
        variables. The request is plain HTTPS, so it runs on both the Node.js and Edge runtimes.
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
