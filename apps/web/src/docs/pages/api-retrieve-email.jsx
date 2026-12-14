import { PUBLIC_API_URL } from '../../lib/snippets'
import { EMAIL_OBJECT_EXAMPLE } from '../../lib/docsData'
import { Callout, Code, DocLink, Endpoint, ExamplePanel, Field, Fields, H2, P, Snippet, Strong } from '../ui'

const NOT_FOUND_EXAMPLE = `HTTP/1.1 404 Not Found

{
  "error": "not_found",
  "message": "No email with that id."
}`

function retrieveSnippets({ apiKey = 'YOUR_API_KEY' } = {}) {
  const endpoint = `${PUBLIC_API_URL}/v1/emails/42`

  const curl = `curl ${endpoint} \\
  -H "Authorization: Bearer ${apiKey}"`

  const node = `const res = await fetch("${endpoint}", {
  headers: { Authorization: "Bearer ${apiKey}" },
})
const email = await res.json()
console.log(email.status)`

  const php = `$ch = curl_init("${endpoint}");
curl_setopt_array($ch, [
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HTTPHEADER => ["Authorization: Bearer ${apiKey}"],
]);
echo curl_exec($ch);`

  return [
    { label: 'cURL', code: curl },
    { label: 'Node.js', code: node },
    { label: 'PHP', code: php },
  ]
}

export default function RetrieveEmail() {
  return (
    <>
      <Endpoint method="GET" path="/v1/emails/{id}" base={PUBLIC_API_URL} />

      <P>
        Returns one email sent from your account through the API, SMTP or a broadcast. Reading needs a{' '}
        <Strong>full-access</Strong> key - a sending-only key gets <Code>403 insufficient_scope</Code>.
      </P>

      <Fields title="Headers" id="headers">
        <Field name="Authorization" type="string" required>
          <Code>Bearer ss_...</Code> - a full-access <DocLink to="api-keys">API key</DocLink>.
        </Field>
      </Fields>

      <Fields title="Path parameters" id="path-parameters">
        <Field name="id" type="integer" required>
          The email&apos;s id, as returned by <DocLink to="api-send-email">Send email</DocLink> and carried on webhooks.
        </Field>
      </Fields>

      <Fields title="Response" id="response">
        <Field name="id" type="integer">
          The email&apos;s id.
        </Field>
        <Field name="message_id" type="string | null">
          The Message-ID assigned by the mail servers. <Code>null</Code> when the email was never handed over.
        </Field>
        <Field name="from" type="string">
          The sender address.
        </Field>
        <Field name="to" type="string[]">
          The To recipients.
        </Field>
        <Field name="cc" type="string[]">
          The Cc recipients.
        </Field>
        <Field name="bcc" type="string[]">
          The Bcc recipients.
        </Field>
        <Field name="reply_to" type="string[]">
          The Reply-To addresses.
        </Field>
        <Field name="subject" type="string">
          The subject line.
        </Field>
        <Field name="tags" type="object[]">
          The tags sent with the email, as <Code>{'{name, value}'}</Code> pairs.
        </Field>
        <Field name="status" type="string">
          <Code>accepted</Code>, <Code>delayed</Code>, <Code>delivered</Code>, <Code>bounced</Code>,{' '}
          <Code>complained</Code>, <Code>rejected</Code> or <Code>failed</Code>. See{' '}
          <DocLink to="send-statuses">Email statuses</DocLink>.
        </Field>
        <Field name="error" type="string | null">
          Why the email was rejected or failed. <Code>null</Code> otherwise.
        </Field>
        <Field name="channel" type="string">
          How it was sent: <Code>api</Code>, <Code>mcp</Code> (the hosted MCP server or the local <Code>sendscape-mcp</Code> package), <Code>smtp</Code>, <Code>broadcast</Code>, <Code>automation</Code> or <Code>sandbox</Code>.
        </Field>
        <Field name="created_at" type="string">
          When the email was sent, ISO 8601.
        </Field>
        <Field name="last_event_at" type="string">
          When the status last changed, ISO 8601. Equal to <Code>created_at</Code> if it never changed.
        </Field>
        <Field name="bounce_type" type="string | null">
          For a bounced email, the bounce type reported by the receiving server (for example <Code>Permanent</Code> or{' '}
          <Code>Transient</Code>). <Code>null</Code> otherwise.
        </Field>
        <Field name="opened_at" type="string | null">
          First open, ISO 8601. Only recorded on domains with <DocLink to="tracking">tracking</DocLink> on.
        </Field>
        <Field name="clicked_at" type="string | null">
          First link click, ISO 8601. Tracking domains only.
        </Field>
        <Field name="open_count" type="integer">
          Number of opens recorded. <Code>0</Code> without tracking.
        </Field>
        <Field name="click_count" type="integer">
          Number of clicks recorded. <Code>0</Code> without tracking.
        </Field>
      </Fields>

      <H2 id="errors">Errors</H2>
      <P>
        An id that does not exist and an id that belongs to another account both return <Code>404 not_found</Code>,
        so ids from elsewhere reveal nothing. See <DocLink to="api-errors">Errors</DocLink>.
      </P>
      <Snippet code={NOT_FOUND_EXAMPLE} label="404" />

      <Callout type="tip">
        Polling for status? <DocLink to="webhooks">Webhooks</DocLink> push every change as it happens. Reads are
        limited to 300 per minute - see <DocLink to="api-rate-limits">Rate limits</DocLink>.
      </Callout>
    </>
  )
}

export function Examples() {
  return (
    <>
      <ExamplePanel title="Request" tabs={retrieveSnippets()} />
      <ExamplePanel title="Response" code={EMAIL_OBJECT_EXAMPLE} label="200" />
    </>
  )
}
