import { PUBLIC_API_URL } from '../../lib/snippets'
import { LIST_EXAMPLE, LIST_PARAMS } from '../../lib/docsData'
import { Callout, Code, DocLink, Endpoint, ExamplePanel, Field, Fields, H2, P, Strong } from '../ui'

// LIST_PARAMS carries the names and meanings; only the types live here.
const PARAM_TYPES = { limit: 'integer', cursor: 'string', status: 'string', tag: 'string', to: 'string', from: 'string', 'since / until': 'string' }

function listSnippets({ apiKey = 'YOUR_API_KEY' } = {}) {
  const endpoint = `${PUBLIC_API_URL}/v1/emails?limit=20&status=bounced&since=2026-09-01`

  const curl = `curl "${endpoint}" \\
  -H "Authorization: Bearer ${apiKey}"`

  const node = `const res = await fetch("${endpoint}", {
  headers: { Authorization: "Bearer ${apiKey}" },
})
const { data, has_more, next_cursor } = await res.json()`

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

export default function ListEmails() {
  return (
    <>
      <Endpoint method="GET" path="/v1/emails" base={PUBLIC_API_URL} />

      <P>
        Lists the emails sent from your account, newest first, with optional filters. Reading needs a{' '}
        <Strong>full-access</Strong> key - a sending-only key gets <Code>403 insufficient_scope</Code>.
      </P>

      <Fields title="Headers" id="headers">
        <Field name="Authorization" type="string" required>
          <Code>Bearer ss_...</Code> - a full-access <DocLink to="api-keys">API key</DocLink>.
        </Field>
      </Fields>

      <Fields title="Query parameters" id="query-parameters">
        {LIST_PARAMS.rows.map(([name, meaning]) => (
          <Field key={name} name={name} type={PARAM_TYPES[name]}>
            {meaning}
          </Field>
        ))}
      </Fields>
      <P>
        Filters combine with AND. An invalid value - an unknown <Code>status</Code>, a malformed <Code>tag</Code>, a{' '}
        <Code>limit</Code> over 100 - returns a <Code>422</Code> validation error.
      </P>

      <Fields title="Response" id="response">
        <Field name="data" type="object[]">
          The page of emails, each an <DocLink to="api-retrieve-email">email object</DocLink>.
        </Field>
        <Field name="has_more" type="boolean">
          <Code>true</Code> when more emails match.
        </Field>
        <Field name="next_cursor" type="string | null">
          Pass it as <Code>cursor</Code> for the next page; <Code>null</Code> on the last one.
        </Field>
      </Fields>

      <H2 id="pagination">Pagination</H2>
      <P>
        Send the same filters with each <Code>cursor</Code> until <Code>has_more</Code> is <Code>false</Code>. Emails
        sent while you page never shift the results. See <DocLink to="api-pagination">Pagination</DocLink> for a
        full loop.
      </P>

      <Callout type="note">
        Emails are kept for your plan&apos;s log retention period, then removed from the list. Reads are limited to
        300 per minute - see <DocLink to="api-rate-limits">Rate limits</DocLink>.
      </Callout>
    </>
  )
}

export function Examples() {
  return (
    <>
      <ExamplePanel title="Request" tabs={listSnippets()} />
      <ExamplePanel title="Response" code={LIST_EXAMPLE} label="200" />
    </>
  )
}
