import { Code2, Paperclip, Webhook } from 'lucide-react'
import { PUBLIC_API_URL, SANDBOX_DOMAIN } from '../../lib/snippets'
import { ERROR_EXAMPLE, SUCCESS_EXAMPLE } from '../../lib/docsData'
import { Callout, Card, CardGroup, Code, DocLink, H2, P, Snippet, UL } from '../ui'

export default function SendWithCurl({ fromDomain }) {
  const endpoint = `${PUBLIC_API_URL}/v1/emails`

  const send = `export SENDSCAPE_API_KEY=ss_YOUR_API_KEY

curl -i -X POST ${endpoint} \\
  -H "Authorization: Bearer $SENDSCAPE_API_KEY" \\
  -H "Content-Type: application/json" \\
  -d '{
    "from": "Acme <hello@${fromDomain}>",
    "to": ["recipient@example.com"],
    "subject": "Hello from cURL",
    "html": "<p>It works!</p>",
    "text": "It works!"
  }'`

  const json = `{
  "from": "Acme <hello@${fromDomain}>",
  "to": ["recipient@example.com"],
  "subject": "Hello from cURL",
  "html": "<p>It works!</p>"
}`

  const fromFile = `curl.exe -i -X POST ${endpoint} \`
  -H "Authorization: Bearer $env:SENDSCAPE_API_KEY" \`
  -H "Content-Type: application/json" \`
  --data-binary "@email.json"`

  const sandbox = `curl -X POST ${endpoint} \\
  -H "Authorization: Bearer $SENDSCAPE_API_KEY" \\
  -H "Content-Type: application/json" \\
  -d '{
    "from": "hello@${fromDomain}",
    "to": ["bounced@${SANDBOX_DOMAIN}"],
    "subject": "Bounce test",
    "text": "Testing the bounce path."
  }'`

  return (
    <>
      <H2 id="prerequisites">Prerequisites</H2>
      <UL>
        <li>
          A <DocLink to="verify-domain">verified domain</DocLink> to send from.
        </li>
        <li>
          An <DocLink to="api-keys">API key</DocLink>.
        </li>
      </UL>

      <H2 id="send-an-email">Send an email</H2>
      <P>
        Export your key, then post the message as JSON to <Code>/v1/emails</Code>. The <Code>-i</Code> flag prints the
        status line so you can see the result.
      </P>
      <Snippet code={send} label="Terminal" />
      <P>
        A <Code>202</Code> means the message was accepted for delivery:
      </P>
      <Snippet code={SUCCESS_EXAMPLE} label="202" />
      <P>
        If something is wrong you get an error code and a message instead - for example a <Code>from</Code> address
        on a domain that is not verified:
      </P>
      <Snippet code={ERROR_EXAMPLE} label="422" />
      <P>
        Every code is listed on the <DocLink to="api-errors">Errors</DocLink> page.
      </P>

      <H2 id="windows-powershell">Windows PowerShell</H2>
      <P>
        PowerShell quotes JSON differently, so put the body in a file and send it with <Code>curl.exe</Code> (plain{' '}
        <Code>curl</Code> can be an alias for <Code>Invoke-WebRequest</Code>):
      </P>
      <Snippet
        tabs={[
          { label: 'email.json', code: json },
          { label: 'PowerShell', code: fromFile },
        ]}
      />

      <H2 id="test-without-sending">Test without sending</H2>
      <P>
        Sandbox addresses simulate an outcome without real delivery, so you can check how your app handles a bounce or
        a complaint.
      </P>
      <Snippet code={sandbox} label="Terminal" />
      <Callout type="tip">
        The full list of sandbox addresses and what each one does is on{' '}
        <DocLink to="testing">Testing with sandbox addresses</DocLink>.
      </Callout>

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
