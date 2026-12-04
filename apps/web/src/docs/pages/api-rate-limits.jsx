import { MAX_BATCH_MESSAGES } from '../../lib/docsData'
import { Callout, Code, DocLink, DocTable, H2, P, Snippet, UL } from '../ui'

// Mirrors the send / send-batch / emails-read limiters in the backend's AppServiceProvider.
const LIMITS = {
  head: ['Endpoint', 'Requests per minute', 'Notes'],
  rows: [
    ['POST /v1/emails', '600', 'About 10 per second.'],
    ['POST /v1/emails/batch', '20', `Each call carries up to ${MAX_BATCH_MESSAGES} emails.`],
    ['GET /v1/emails, GET /v1/emails/{id}', '300', 'One shared read bucket, separate from sending.'],
  ],
}

const RATE_LIMITED_EXAMPLE = `HTTP/1.1 429 Too Many Requests
Retry-After: 12
X-RateLimit-Limit: 600
X-RateLimit-Remaining: 0

{
  "error": "rate_limited",
  "message": "Too many requests - slow down and retry after 12s."
}`

const QUOTA_EXAMPLE = `HTTP/1.1 429 Too Many Requests

{
  "error": "quota_exceeded",
  "message": "Your daily sending quota has been reached."
}`

export default function ApiRateLimits() {
  return (
    <>
      <P>
        Rate limits cap how fast you can call the API. They are counted per account - every API key on the account
        shares the same buckets - and each endpoint group has its own bucket, so polling for
        status never eats into send capacity.
      </P>
      <DocTable {...LIMITS} />

      <H2 id="headers">Rate limit headers</H2>
      <P>
        Responses carry <Code>X-RateLimit-Limit</Code> and <Code>X-RateLimit-Remaining</Code>. A <Code>429</Code>{' '}
        adds <Code>Retry-After</Code> - the seconds to wait before the bucket has room again.
      </P>
      <Snippet code={RATE_LIMITED_EXAMPLE} label="429" />

      <H2 id="rate-limits-vs-quotas">Rate limits vs quotas</H2>
      <P>
        Both answer <Code>429</Code>, but they mean different things - branch on the <Code>error</Code> code:
      </P>
      <UL>
        <li>
          <Code>rate_limited</Code> - you called too fast. Nothing was processed. Wait for <Code>Retry-After</Code>{' '}
          and retry.
        </li>
        <li>
          <Code>quota_exceeded</Code> - your plan&apos;s daily or monthly email allowance is used up. Retrying will keep
          failing until the quota resets or you upgrade; there is no <Code>Retry-After</Code>. See{' '}
          <DocLink to="quotas">Limits and plans</DocLink>.
        </li>
      </UL>
      <Snippet code={QUOTA_EXAMPLE} label="429" />
      <P>
        Rate limits count requests; quotas count recipients. One email to three addresses is one request but three
        units of quota.
      </P>

      <H2 id="handling-429">Handling a 429</H2>
      <UL>
        <li>
          On <Code>rate_limited</Code>, sleep for <Code>Retry-After</Code> seconds and retry. A client-side queue that
          stays under the limit avoids the error altogether.
        </li>
        <li>
          For high volume, prefer <DocLink to="api-send-batch">batch sends</DocLink> - 20 calls a minute of{' '}
          {MAX_BATCH_MESSAGES} emails each is {(20 * MAX_BATCH_MESSAGES).toLocaleString('en-US')} emails, against 600 single sends.
        </li>
        <li>
          On <Code>quota_exceeded</Code>, stop sending and alert - do not retry in a loop.
        </li>
      </UL>
      <Callout type="note">
        A rate-limited request never claims its <Code>Idempotency-Key</Code>, so retry with the same key. See{' '}
        <DocLink to="api-idempotency">Idempotency</DocLink>.
      </Callout>
    </>
  )
}
