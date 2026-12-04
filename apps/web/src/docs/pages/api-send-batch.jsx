import { PUBLIC_API_URL } from '../../lib/snippets'
import {
  BATCH_REQUEST_EXAMPLE,
  BATCH_RESPONSE_EXAMPLE,
  BATCH_VALIDATION_EXAMPLE,
  MAX_BATCH_MESSAGES,
  MAX_RECIPIENTS_PER_MESSAGE,
} from '../../lib/docsData'
import { Callout, Code, DocLink, Endpoint, ExamplePanel, Field, Fields, H2, P, Snippet, UL } from '../ui'

function batchSnippets({ apiKey = 'YOUR_API_KEY', fromDomain = 'yourdomain.com' } = {}) {
  const endpoint = `${PUBLIC_API_URL}/v1/emails/batch`
  const from = `hello@${fromDomain}`

  const curl = `curl -X POST ${endpoint} \\
  -H "Authorization: Bearer ${apiKey}" \\
  -H "Content-Type: application/json" \\
  -H "Idempotency-Key: nightly-2026-09-07" \\
  -d '[
    {
      "from": "${from}",
      "to": ["a@example.com"],
      "subject": "Hi A",
      "text": "Your report is ready."
    },
    {
      "from": "${from}",
      "to": ["b@example.com"],
      "subject": "Hi B",
      "text": "Your report is ready."
    }
  ]'`

  const node = `const res = await fetch("${endpoint}", {
  method: "POST",
  headers: {
    Authorization: "Bearer ${apiKey}",
    "Content-Type": "application/json",
    "Idempotency-Key": "nightly-2026-09-07",
  },
  body: JSON.stringify([
    { from: "${from}", to: ["a@example.com"], subject: "Hi A", text: "Your report is ready." },
    { from: "${from}", to: ["b@example.com"], subject: "Hi B", text: "Your report is ready." },
  ]),
})
const { data } = await res.json()`

  const php = `$ch = curl_init("${endpoint}");
curl_setopt_array($ch, [
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_POST => true,
  CURLOPT_HTTPHEADER => [
    "Authorization: Bearer ${apiKey}",
    "Content-Type: application/json",
    "Idempotency-Key: nightly-2026-09-07",
  ],
  CURLOPT_POSTFIELDS => json_encode([
    ["from" => "${from}", "to" => ["a@example.com"], "subject" => "Hi A", "text" => "Your report is ready."],
    ["from" => "${from}", "to" => ["b@example.com"], "subject" => "Hi B", "text" => "Your report is ready."],
  ]),
]);
echo curl_exec($ch);`

  return [
    { label: 'cURL', code: curl },
    { label: 'Node.js', code: node },
    { label: 'PHP', code: php },
  ]
}

export default function SendBatch() {
  return (
    <>
      <Endpoint method="POST" path="/v1/emails/batch" base={PUBLIC_API_URL} />

      <P>
        Send up to {MAX_BATCH_MESSAGES} different emails in one request - one per customer, each with its own
        recipients, subject and body. The body is a JSON array; each item takes the same fields as{' '}
        <DocLink to="api-send-email">Send email</DocLink>, except <Code>attachments</Code>.
      </P>

      <Fields title="Headers" id="headers">
        <Field name="Authorization" type="string" required>
          <Code>Bearer ss_...</Code> - a full-access or sending-only <DocLink to="api-keys">API key</DocLink>.
        </Field>
        <Field name="Idempotency-Key" type="string">
          Optional, up to 256 characters. One key covers the whole batch. See{' '}
          <DocLink to="api-idempotency">Idempotency</DocLink>.
        </Field>
      </Fields>

      <Fields title="Body" id="body">
        <Field name="[ ]" type="object[]" required>
          An array of 1 to {MAX_BATCH_MESSAGES} message objects: <Code>from</Code>, <Code>to</Code>,{' '}
          <Code>subject</Code>, <Code>html</Code> and/or <Code>text</Code>, plus optional <Code>cc</Code>,{' '}
          <Code>bcc</Code>, <Code>reply_to</Code>, <Code>headers</Code> and <Code>tags</Code>. Each message may have up
          to {MAX_RECIPIENTS_PER_MESSAGE} recipients. Anything else - an object, an empty array, more than{' '}
          {MAX_BATCH_MESSAGES} items - is refused with <Code>422 invalid_batch</Code>.
        </Field>
      </Fields>

      <Fields title="Response" id="response">
        <Field name="data" type="object[]">
          One result per message, in request order. A sent message has <Code>id</Code>, <Code>message_id</Code> and{' '}
          <Code>status</Code> (<Code>accepted</Code>), as on <DocLink to="api-send-email">Send email</DocLink>. A
          refused one has <Code>error</Code> and <Code>message</Code> instead.
        </Field>
      </Fields>

      <H2 id="validation">Validation is all-or-nothing</H2>
      <P>
        Every message is validated before any is sent. If one fails, nothing is sent and the call returns{' '}
        <Code>422 batch_validation_failed</Code> with the errors keyed by array index. Per-message codes include{' '}
        <Code>validation_failed</Code> (with a <Code>fields</Code> object), <Code>invalid_message</Code> (the item is
        not an object), <Code>missing_body</Code>, <Code>too_many_recipients</Code> and{' '}
        <Code>attachments_not_allowed_in_batch</Code>.
      </P>
      <Snippet code={BATCH_VALIDATION_EXAMPLE} label="422" />

      <H2 id="sending">Sending is per message</H2>
      <P>
        A valid batch is sent in order and answers <Code>200</Code>. Each message is checked and counted against your
        quota on its own, so a suppressed recipient or unverified domain in one message fails only that message - the
        others still go out. Always read each entry of <Code>data</Code>; a <Code>200</Code> does not mean every
        message was sent.
      </P>
      <P>
        Some refusals are about the account or region, not the message: <Code>account_paused</Code>,{' '}
        <Code>tenant_paused</Code>, <Code>sending_unavailable</Code> and <Code>quota_exceeded</Code>. When one occurs the batch stops sending, and every
        remaining message gets that same error without being sent.
      </P>

      <H2 id="limits">Limits</H2>
      <UL>
        <li>Up to {MAX_BATCH_MESSAGES} messages per request.</li>
        <li>
          No attachments - send those one at a time with <DocLink to="api-send-email">Send email</DocLink>.
        </li>
        <li>
          20 batch requests per minute. See <DocLink to="api-rate-limits">Rate limits</DocLink>.
        </li>
      </UL>

      <Callout type="tip">
        Every recipient of every message counts once against your quota. See{' '}
        <DocLink to="quotas">Limits and plans</DocLink>.
      </Callout>
    </>
  )
}

export function Examples({ fromDomain }) {
  return (
    <>
      <ExamplePanel title="Request" tabs={batchSnippets({ fromDomain })} />
      <ExamplePanel title="Response" code={BATCH_RESPONSE_EXAMPLE} label="200" />
      <ExamplePanel title="Raw request" code={BATCH_REQUEST_EXAMPLE} label="HTTP" />
    </>
  )
}
