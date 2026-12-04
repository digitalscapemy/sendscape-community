import { PUBLIC_API_URL } from '../../lib/snippets'
import { BATCH_RESPONSE_EXAMPLE, BATCH_VALIDATION_EXAMPLE, MAX_BATCH_MESSAGES } from '../../lib/docsData'
import { Callout, Code, DocLink, DocTable, H2, OL, P, Snippet, Strong } from '../ui'

function batchSnippets(fromDomain) {
  const endpoint = `${PUBLIC_API_URL}/v1/emails/batch`
  const from = `Acme <hello@${fromDomain}>`

  const curl = `curl -X POST ${endpoint} \\
  -H "Authorization: Bearer YOUR_API_KEY" \\
  -H "Content-Type: application/json" \\
  -H "Idempotency-Key: digest-2026-10-29" \\
  -d '[
    {
      "from": "${from}",
      "to": ["ana@example.com"],
      "subject": "Your weekly digest, Ana",
      "html": "<p>Hi Ana, here is your week.</p>"
    },
    {
      "from": "${from}",
      "to": ["ben@example.com"],
      "subject": "Your weekly digest, Ben",
      "html": "<p>Hi Ben, here is your week.</p>"
    }
  ]'`

  const node = `const users = [
  { name: "Ana", email: "ana@example.com" },
  { name: "Ben", email: "ben@example.com" },
]

const res = await fetch("${endpoint}", {
  method: "POST",
  headers: {
    Authorization: "Bearer YOUR_API_KEY",
    "Content-Type": "application/json",
    "Idempotency-Key": "digest-2026-10-29",
  },
  body: JSON.stringify(users.map((u) => ({
    from: "${from}",
    to: [u.email],
    subject: \`Your weekly digest, \${u.name}\`,
    html: \`<p>Hi \${u.name}, here is your week.</p>\`,
    tags: [{ name: "category", value: "digest" }],
  }))),
})
const { data } = await res.json()
// data[i] is the result for users[i]`

  return [
    { label: 'cURL', code: curl },
    { label: 'Node.js', code: node },
  ]
}

export default function BatchSending({ fromDomain }) {
  return (
    <>
      <P>
        <Code>POST /v1/emails/batch</Code> sends up to {MAX_BATCH_MESSAGES} different emails in one request - each
        with its own recipients, subject and body. Use it for digests, notifications and anything else where every
        recipient gets their own copy. The full reference is <DocLink to="api-send-batch">Send batch emails</DocLink>.
      </P>

      <Snippet tabs={batchSnippets(fromDomain)} />

      <P>
        The body is a JSON array of 1 to {MAX_BATCH_MESSAGES} messages, each shaped exactly like a{' '}
        <DocLink to="send-email">single send</DocLink>: <Code>from</Code>, <Code>to</Code>, <Code>subject</Code>,{' '}
        <Code>html</Code> or <Code>text</Code>, plus optional <Code>cc</Code>, <Code>bcc</Code>,{' '}
        <Code>reply_to</Code>, <Code>headers</Code> and <Code>tags</Code>. An empty array, an object, or more than{' '}
        {MAX_BATCH_MESSAGES} messages returns <Code>422 invalid_batch</Code>.
      </P>

      <H2 id="how-it-works">How a batch is processed</H2>
      <OL>
        <li>
          <Strong>Validate everything.</Strong> Every message is checked before any is sent. If even one is malformed,
          the whole request fails and nothing goes out.
        </li>
        <li>
          <Strong>Send in order.</Strong> Each message is then sent on its own, with its own quota and its own result.
          One suppressed recipient does not stop the others.
        </li>
      </OL>

      <H2 id="validation">All-or-nothing validation</H2>
      <P>
        Structural problems - a missing field, an invalid address, no body, too many recipients, an attachment -
        fail the batch with <Code>batch_validation_failed</Code>. <Code>errors</Code> is keyed by the zero-based index
        of each bad message, so you can fix exactly those and resend the whole array.
      </P>
      <Snippet code={BATCH_VALIDATION_EXAMPLE} label="422" />

      <H2 id="results">Per-message results</H2>
      <P>
        A batch that passes validation returns <Code>200</Code> with one entry in <Code>data</Code> per message, in the
        order you sent them. A sent message looks like a <Code>POST /v1/emails</Code> response; a refused one carries
        an <Code>error</Code> and <Code>message</Code>:
      </P>
      <Snippet code={BATCH_RESPONSE_EXAMPLE} label="200" />
      <P>
        Rules that depend on your account rather than the request shape are checked here, per message: a verified{' '}
        <Code>from</Code> domain, suppressed recipients, reserved <DocLink to="custom-headers">headers</DocLink>, the{' '}
        <DocLink to="tags">tag</DocLink> character set and your quota. Always check each entry - a <Code>200</Code> does
        not mean every message was sent.
      </P>

      <H2 id="early-stop">When a batch stops early</H2>
      <P>
        Some refusals are about the account, not the message. When one of these happens, the remaining messages are
        not attempted and each gets the same error:
      </P>
      <DocTable
        head={['Error', 'Meaning']}
        rows={[
          ['quota_exceeded', 'Your daily or monthly quota ran out partway through. Messages before it were sent.'],
          ['account_paused', 'Your account is paused and cannot send.'],
          ['tenant_paused', 'Sending was paused for reputation reasons. Contact support.'],
          ['sending_unavailable', 'Sending from this region is temporarily unavailable. Safe to retry later.'],
        ]}
      />

      <H2 id="quota">Quota</H2>
      <P>
        A batch is not one send: every recipient of every message counts once against your quota, the same as sending
        the messages one by one. See <DocLink to="quotas">Limits and plans</DocLink>.
      </P>

      <H2 id="no-attachments">No attachments</H2>
      <P>
        Batch messages cannot carry files. A message with an <Code>attachments</Code> key - even an empty array - fails
        validation with <Code>attachments_not_allowed_in_batch</Code>. Send emails with{' '}
        <DocLink to="attachments">attachments</DocLink> one at a time on <Code>POST /v1/emails</Code>.
      </P>

      <H2 id="idempotency">Retrying safely</H2>
      <P>
        Send an <Code>Idempotency-Key</Code> header with the batch. If the request times out and you retry with the
        same key and the same body within 24 hours, you get the original response back instead of sending all{' '}
        {MAX_BATCH_MESSAGES} emails twice. Reusing a key with a different body returns{' '}
        <Code>422 idempotency_key_reused</Code>. See <DocLink to="api-idempotency">Idempotency</DocLink>.
      </P>
      <Callout type="warning">
        A replayed batch returns the stored results, failures included. To retry only the messages that failed, send
        them in a new request with a new key.
      </Callout>
    </>
  )
}
