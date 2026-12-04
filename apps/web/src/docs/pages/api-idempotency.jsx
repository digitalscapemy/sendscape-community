import { PUBLIC_API_URL } from '../../lib/snippets'
import { IDEMPOTENCY_EXAMPLE, IDEMPOTENCY_TTL_HOURS } from '../../lib/docsData'
import { Callout, Code, DocLink, DocTable, H2, P, Snippet, UL } from '../ui'

const OUTCOMES = {
  head: ['Retry with the same key', 'Result'],
  rows: [
    ['Same body, first request finished', 'The stored response - same status and body - with Idempotency-Replayed: true. Nothing is sent.'],
    ['Same body, first request still running', '409 idempotency_in_progress. Retry a few seconds later.'],
    ['Different body', '422 idempotency_key_reused. Use a new key for a new request.'],
    ['Key longer than 256 characters', '422 idempotency_key_invalid.'],
    [`After ${IDEMPOTENCY_TTL_HOURS} hours`, 'The key has expired and the request runs as new.'],
  ],
}

const STORED = {
  head: ['First response', 'Stored for replay?'],
  rows: [
    ['2xx (202 send, 200 batch)', 'Yes'],
    ['422 (validation, unverified domain, suppressed recipient...)', 'Yes - the same request gets the same verdict.'],
    ['429 (rate limited, quota exceeded)', 'No - the key is released, retry with it later.'],
    ['403 (paused account, key domain mismatch)', 'No - released.'],
    ['5xx', 'No - released.'],
  ],
}

const CURL = `curl -X POST ${PUBLIC_API_URL}/v1/emails \\
  -H "Authorization: Bearer YOUR_API_KEY" \\
  -H "Content-Type: application/json" \\
  -H "Idempotency-Key: order-42-receipt" \\
  -d '{ "from": "hello@yourdomain.com", "to": "user@example.com", "subject": "Your receipt", "text": "Thanks!" }'`

export default function ApiIdempotency() {
  return (
    <>
      <P>
        A network timeout leaves you guessing whether a send went out. Add an <Code>Idempotency-Key</Code> header and
        you can retry blindly: the same key never sends twice within {IDEMPOTENCY_TTL_HOURS} hours.
      </P>
      <Snippet code={CURL} label="cURL" />

      <H2 id="how-it-works">How it works</H2>
      <P>
        The key is any string up to 256 characters that is unique to one logical send - an order id plus the email
        type works well. It is accepted on both <DocLink to="api-send-email">POST /v1/emails</DocLink> and{' '}
        <DocLink to="api-send-batch">POST /v1/emails/batch</DocLink>, and is remembered per API key for{' '}
        {IDEMPOTENCY_TTL_HOURS} hours together with a fingerprint of the request body.
      </P>
      <Snippet code={IDEMPOTENCY_EXAMPLE} label="Idempotency-Key" />
      <DocTable {...OUTCOMES} />
      <P>
        The body fingerprint ignores the order of JSON object keys, so re-serialising the same payload still matches.
        Array order does count. Every response to a keyed request echoes the <Code>Idempotency-Key</Code> header.
      </P>

      <H2 id="what-is-stored">What is stored</H2>
      <P>
        Only verdicts about the request itself are remembered. Verdicts about a moment - a full quota, a pause, a
        server error - release the key so the same request can succeed later.
      </P>
      <DocTable {...STORED} />

      <H2 id="batches">Batches</H2>
      <UL>
        <li>
          The whole array is one request: one key covers the batch, and a replay returns the full per-message result
          list.
        </li>
        <li>
          A batch answers <Code>200</Code> even when some messages were refused, and that <Code>200</Code> is stored.
          To resend only the failed messages, put them in a new batch with a new key.
        </li>
      </UL>

      <Callout type="tip">
        Generate the key when the work is created (when the order is placed), not when the request is made - a key
        made fresh on each attempt protects nothing.
      </Callout>
    </>
  )
}
