import { PUBLIC_API_URL } from '../../lib/snippets'
import { Code, DocLink, Endpoint, ExamplePanel, Field, Fields, H2, P, Strong } from '../ui'

const LIST_EXAMPLE = `{
  "data": [
    {
      "id": 812,
      "object": "received_email",
      "domain": "acme.com",
      "status": "received",
      "from": "jane@customer.com",
      "to": ["support@acme.com"],
      "subject": "Order #1042",
      "text": null,
      "html": null,
      "attachments": [{ "index": 0, "filename": "receipt.pdf", "content_type": "application/pdf", "size": 48211 }],
      "received_at": "2026-10-31T09:00:01+08:00"
    }
  ],
  "has_more": false,
  "next_cursor": null
}`

function snippets(path) {
  const url = `${PUBLIC_API_URL}${path}`

  return [
    { label: 'cURL', code: `curl "${url}" \\\n  -H "Authorization: Bearer YOUR_API_KEY"` },
    {
      label: 'Node.js',
      code: `const res = await fetch("${url}", {\n  headers: { Authorization: "Bearer YOUR_API_KEY" },\n})\nconst body = await res.json()`,
    },
  ]
}

export default function ApiReceivedEmails() {
  return (
    <>
      <Endpoint method="GET" path="/v1/emails/receiving" base={PUBLIC_API_URL} />
      <P>
        Lists email <Strong>received</Strong> on your domains, newest first. List rows carry no bodies or headers: fetch
        one email for those. Needs a <Strong>full-access</Strong> key; a key bound to one domain sees only that
        domain's mail. Set up receiving first - see <DocLink to="receiving">Receiving emails</DocLink>.
      </P>

      <Fields title="Query parameters" id="query-parameters">
        <Field name="limit" type="integer">1-100, default 20.</Field>
        <Field name="cursor" type="string"><Code>next_cursor</Code> from the previous page.</Field>
        <Field name="domain" type="string">Only mail received on this domain, e.g. <Code>acme.com</Code>.</Field>
        <Field name="status" type="string"><Code>received</Code> or <Code>dropped</Code>.</Field>
        <Field name="to" type="string">Exact recipient address.</Field>
        <Field name="from" type="string">Exact sender address.</Field>
        <Field name="search" type="string">Text in the subject, sender or recipient.</Field>
        <Field name="since / until" type="string">ISO date or datetime. A bare <Code>until</Code> date covers that whole day.</Field>
      </Fields>
      <ExamplePanel title="Request" tabs={snippets('/v1/emails/receiving?domain=acme.com&limit=20')} />
      <ExamplePanel title="Response" code={LIST_EXAMPLE} />

      <H2 id="retrieve">Retrieve one</H2>
      <Endpoint method="GET" path="/v1/emails/receiving/{id}" base={PUBLIC_API_URL} />
      <P>
        Returns the email with <Code>text</Code>, <Code>html</Code> (each stored up to 500 KB, <Code>truncated</Code>{' '}
        when cut), <Code>headers</Code>, the attachment list and the spam, virus, SPF, DKIM and DMARC verdicts. An id
        that is not yours is a <Code>404</Code>. Each attachment carries a <Code>download_url</Code> and the email a{' '}
        <Code>raw_download_url</Code> (the original <Code>.eml</Code>): signed links straight to storage, valid for one
        hour. Fetch the email again for fresh ones.
      </P>
      <ExamplePanel title="Request" tabs={snippets('/v1/emails/receiving/812')} />

      <H2 id="attachments">Download an attachment</H2>
      <Endpoint method="GET" path="/v1/emails/receiving/{id}/attachments/{index}" base={PUBLIC_API_URL} />
      <P>
        Redirects (<Code>302</Code>) to the attachment's signed storage link, so follow redirects in your HTTP client.
        The file keeps its original filename and content type. <Code>index</Code> is the{' '}
        <Code>index</Code> field of the attachment list. Dropped emails keep no content, so their attachments are a{' '}
        <Code>404</Code>.
      </P>
      <ExamplePanel title="Request" tabs={snippets('/v1/emails/receiving/812/attachments/0')} />
    </>
  )
}
