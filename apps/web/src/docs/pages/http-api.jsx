import { PUBLIC_API_URL, apiSnippets } from '../../lib/snippets'
import { API_KEY_PERMISSIONS, ERROR_EXAMPLE } from '../../lib/docsData'
import { Callout, Card, CardGroup, Code, DocLink, DocTable, H2, P, Snippet } from '../ui'

const RESPONSE_CODES = {
  head: ['Status', 'Meaning'],
  rows: [
    ['200', 'OK - a read, or a batch that was processed (check each result).'],
    ['202', 'Accepted - the email was handed to the mail servers for delivery.'],
    ['401', 'The API key is missing, invalid or expired.'],
    ['403', 'The key may not do this (scope or domain binding), or the account cannot send.'],
    ['404', 'No such email on your account, or no such route.'],
    ['409', 'A request with the same Idempotency-Key is still running.'],
    ['422', 'The request failed validation or was refused (unverified domain, suppressed recipient).'],
    ['429', 'Rate limited, or your sending quota is used up.'],
    ['5xx', 'Something failed on our side or at the mail provider. Retry with backoff.'],
  ],
}

export default function HttpApi({ fromDomain }) {
  return (
    <>
      <P>
        The Sendscape API is a JSON REST API. Every request is authenticated with an API key, every body is JSON, and
        every response - including errors - is JSON.
      </P>

      <H2 id="base-url">Base URL</H2>
      <P>All endpoints live under one host, versioned in the path:</P>
      <Snippet code={`${PUBLIC_API_URL}/v1`} label="Base URL" />

      <H2 id="authentication">Authentication</H2>
      <P>
        Send your API key as a bearer token on every request. Keys start with <Code>ss_</Code> and are created on the{' '}
        <DocLink to="api-keys">API keys</DocLink> page; the full key is shown once.
      </P>
      <Snippet code="Authorization: Bearer ss_..." label="Header" />
      <P>
        A key is either full-access or sending-only. Both can send; only a full-access key can read your emails. A key
        can also be bound to one sending domain, and can carry an expiry date.
      </P>
      <DocTable {...API_KEY_PERMISSIONS} />
      <Callout type="warning">
        API keys are secrets. Call the API from your server, never from a browser or mobile app, and use a
        sending-only key wherever reading is not needed.
      </Callout>

      <H2 id="request-format">Request format</H2>
      <P>
        Send bodies as JSON with <Code>Content-Type: application/json</Code>. Query parameters on <Code>GET</Code>{' '}
        endpoints are plain URL parameters. Ids are integers; timestamps are ISO 8601 strings in your account’s timezone, with its UTC offset.
      </P>
      <Snippet tabs={apiSnippets({ fromDomain })} />

      <H2 id="response-codes">Response codes</H2>
      <P>
        Success is a <Code>2xx</Code>. Every error carries a machine-readable <Code>error</Code> code and a
        human-readable <Code>message</Code> - branch on <Code>error</Code>, not on the message text.
      </P>
      <DocTable {...RESPONSE_CODES} />
      <Snippet code={ERROR_EXAMPLE} label="422" />
      <P>
        Field validation failures are the one exception: they return <Code>422</Code> with a <Code>message</Code> and
        a per-field <Code>errors</Code> object. See <DocLink to="api-errors">Errors</DocLink> for every code.
      </P>

      <H2 id="endpoints">Endpoints</H2>
      <CardGroup>
        <Card title="Send email" to="api-send-email">
          <Code>POST /v1/emails</Code> - one email to up to 50 recipients.
        </Card>
        <Card title="Send batch emails" to="api-send-batch">
          <Code>POST /v1/emails/batch</Code> - up to 100 different emails in one call.
        </Card>
        <Card title="Retrieve email" to="api-retrieve-email">
          <Code>{'GET /v1/emails/{id}'}</Code> - one email with its status and engagement.
        </Card>
        <Card title="List emails" to="api-list-emails">
          <Code>GET /v1/emails</Code> - your emails newest first, filtered and paginated.
        </Card>
      </CardGroup>

      <H2 id="more">Conventions</H2>
      <CardGroup>
        <Card title="Errors" to="api-errors">
          Every error code and what to do about it.
        </Card>
        <Card title="Rate limits" to="api-rate-limits">
          Requests per minute per endpoint, and handling a 429.
        </Card>
        <Card title="Pagination" to="api-pagination">
          Walk a list with limit, has_more and next_cursor.
        </Card>
        <Card title="Idempotency" to="api-idempotency">
          Retry a send without sending it twice.
        </Card>
      </CardGroup>
    </>
  )
}
