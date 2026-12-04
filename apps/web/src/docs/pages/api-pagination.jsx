import { PUBLIC_API_URL } from '../../lib/snippets'
import { LIST_EXAMPLE } from '../../lib/docsData'
import { Callout, Code, DocLink, Field, Fields, H2, P, Snippet } from '../ui'

const LOOP_SNIPPETS = [
  {
    label: 'Node.js',
    code: `const emails = []
let cursor = null

do {
  const params = new URLSearchParams({ limit: "100", status: "bounced" })
  if (cursor) params.set("cursor", cursor)

  const res = await fetch(\`${PUBLIC_API_URL}/v1/emails?\${params}\`, {
    headers: { Authorization: "Bearer YOUR_API_KEY" },
  })
  const page = await res.json()

  emails.push(...page.data)
  cursor = page.has_more ? page.next_cursor : null
} while (cursor)`,
  },
  {
    label: 'PHP',
    code: `$emails = [];
$cursor = null;

do {
    $query = http_build_query(array_filter([
        'limit' => 100,
        'status' => 'bounced',
        'cursor' => $cursor,
    ]));

    $ch = curl_init("${PUBLIC_API_URL}/v1/emails?$query");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ["Authorization: Bearer YOUR_API_KEY"],
    ]);
    $page = json_decode(curl_exec($ch), true);

    array_push($emails, ...$page['data']);
    $cursor = $page['has_more'] ? $page['next_cursor'] : null;
} while ($cursor);`,
  },
]

export default function ApiPagination() {
  return (
    <>
      <P>
        List endpoints return results newest first, one page at a time, with a cursor to fetch the next page. Today
        that is <DocLink to="api-list-emails">List emails</DocLink>.
      </P>

      <Fields title="Query parameters" id="query-parameters">
        <Field name="limit" type="integer" defaultValue={20}>
          Page size, from 1 to 100.
        </Field>
        <Field name="cursor" type="string">
          The <Code>next_cursor</Code> from the previous page. Omit it for the first page.
        </Field>
      </Fields>

      <Fields title="Response" id="response">
        <Field name="data" type="object[]">
          The page of results.
        </Field>
        <Field name="has_more" type="boolean">
          <Code>true</Code> when there is at least one more page.
        </Field>
        <Field name="next_cursor" type="string | null">
          Pass it as <Code>cursor</Code> to get the next page. <Code>null</Code> on the last page.
        </Field>
      </Fields>
      <Snippet code={LIST_EXAMPLE} label="Response" />

      <H2 id="walking-a-list">Walking a list</H2>
      <P>
        Keep requesting with the last <Code>next_cursor</Code> until <Code>has_more</Code> is <Code>false</Code>.
        Send the same filters on every page - the cursor only marks where the previous page ended.
      </P>
      <Snippet tabs={LOOP_SNIPPETS} />

      <H2 id="cursor-behaviour">Cursor behaviour</H2>
      <P>
        Treat the cursor as opaque: store it and send it back, but do not build or edit one. A cursor the API did not
        issue is refused with <Code>422 invalid_cursor</Code> - start again without it.
      </P>
      <Callout type="note">
        Pages are anchored to a position in the list, not an offset, so emails sent while you walk it never shift or
        repeat results. They appear at the top of a fresh first page.
      </Callout>
    </>
  )
}
