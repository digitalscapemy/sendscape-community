import { API_ERRORS, ERROR_EXAMPLE } from '../../lib/docsData'
import { Callout, Code, DocLink, DocTable, H2, P, Snippet, UL } from '../ui'

const VALIDATION_EXAMPLE = `HTTP/1.1 422 Unprocessable Content

{
  "message": "The subject field is required.",
  "errors": {
    "subject": ["The subject field is required."]
  }
}`

// The table split by status class, so each group reads on its own.
const byStatus = (test) => ({ head: API_ERRORS.head, rows: API_ERRORS.rows.filter(([status]) => test(Number(status))) })

export default function ApiErrors() {
  return (
    <>
      <H2 id="error-envelope">Error envelope</H2>
      <P>
        Every error from <Code>/v1</Code> is JSON with a stable machine code in <Code>error</Code> and a
        human-readable <Code>message</Code>. Branch on <Code>error</Code>; the message wording can change.
      </P>
      <Snippet code={ERROR_EXAMPLE} label="422" />
      <P>
        Field validation is the one different shape: a <Code>422</Code> with a <Code>message</Code> and an{' '}
        <Code>errors</Code> object keyed by field, and no <Code>error</Code> code.
      </P>
      <Snippet code={VALIDATION_EXAMPLE} label="422" />

      <H2 id="authentication-and-access">Authentication and access</H2>
      <DocTable {...byStatus((s) => s === 401 || s === 403)} />

      <H2 id="request-errors">Request errors</H2>
      <P>
        The request itself is wrong. Retrying it unchanged gives the same answer - fix the request first.
      </P>
      <DocTable {...byStatus((s) => s === 404 || s === 405 || s === 413 || s === 422)} />

      <H2 id="retryable-errors">Retryable errors</H2>
      <DocTable {...byStatus((s) => s === 409 || s === 429 || s >= 500)} />

      <H2 id="retrying">Retrying</H2>
      <UL>
        <li>
          <Code>429 rate_limited</Code> - wait for the <Code>Retry-After</Code> header, then retry. See{' '}
          <DocLink to="api-rate-limits">Rate limits</DocLink>.
        </li>
        <li>
          <Code>429 quota_exceeded</Code> - retry after your daily or monthly quota resets, or upgrade. See{' '}
          <DocLink to="quotas">Limits and plans</DocLink>.
        </li>
        <li>
          <Code>409 idempotency_in_progress</Code> - the first request with that key is still running. Retry the same
          request a few seconds later.
        </li>
        <li>
          <Code>502</Code> - the mail provider refused the message; it was not sent and its quota is refunded. Retry
          with backoff, as with any other <Code>5xx</Code>.
        </li>
        <li>
          <Code>4xx</Code> other than the above - do not retry as-is. Fix the key, the domain or the payload.
        </li>
      </UL>
      <Callout type="tip">
        Send an <Code>Idempotency-Key</Code> with every <Code>POST</Code> so a retry after a timeout can never send
        twice. See <DocLink to="api-idempotency">Idempotency</DocLink>.
      </Callout>
    </>
  )
}
