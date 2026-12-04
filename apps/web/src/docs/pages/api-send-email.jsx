import { PUBLIC_API_URL, advancedApiSnippets, apiSnippets } from '../../lib/snippets'
import { ERROR_EXAMPLE, MAX_ATTACHMENT_MB, MAX_HEADERS, MAX_RECIPIENTS_PER_MESSAGE, MAX_TAGS, SUCCESS_EXAMPLE } from '../../lib/docsData'
import { Callout, Code, DocLink, Endpoint, ExamplePanel, Field, Fields, H2, P, Snippet } from '../ui'

export default function SendEmail() {
  return (
    <>
      <Endpoint method="POST" path="/v1/emails" base={PUBLIC_API_URL} />

      <P>
        Authenticate with an API key in the <Code>Authorization: Bearer ss_...</Code> header; the body is JSON. A <Code>202</Code> means the message was
        accepted for delivery - follow it with <DocLink to="webhooks">webhooks</DocLink> or{' '}
        <DocLink to="api-retrieve-email">Retrieve email</DocLink>.
      </P>

      <Fields title="Headers" id="headers">
        <Field name="Authorization" type="string" required>
          <Code>Bearer ss_...</Code> - a full-access or sending-only <DocLink to="api-keys">API key</DocLink>.
        </Field>
        <Field name="Idempotency-Key" type="string">
          Optional, up to 256 characters. Retrying with the same key and body within 24 hours returns the first response
          instead of sending again. See <DocLink to="api-idempotency">Idempotency</DocLink>.
        </Field>
      </Fields>

      <Fields title="Body parameters" id="body-parameters">
        <Field name="from" type="string" required>
          Sender, as <Code>hello@yourdomain.com</Code> or <Code>{'"Acme <hello@yourdomain.com>"'}</Code>. The domain must
          be <DocLink to="verify-domain">verified</DocLink> on your account; a verified domain also covers its subdomains.
        </Field>
        <Field name="to" type="string | string[]" required>
          One address or an array. Everyone listed sees each other; send one request per person for private copies.
        </Field>
        <Field name="subject" type="string" required>
          Up to 255 characters.
        </Field>
        <Field name="html" type="string">
          The HTML body. At least one of <Code>html</Code> or <Code>text</Code> is required.
        </Field>
        <Field name="text" type="string">
          The plain-text body. Sending it alongside <Code>html</Code> helps deliverability.
        </Field>
        <Field name="cc" type="string | string[]">
          Carbon-copy recipients.
        </Field>
        <Field name="bcc" type="string | string[]">
          Blind-copy recipients, never visible to the others. <Code>to</Code>, <Code>cc</Code> and <Code>bcc</Code>{' '}
          together may hold at most {MAX_RECIPIENTS_PER_MESSAGE} addresses.
        </Field>
        <Field name="reply_to" type="string | string[]">
          Up to 10 Reply-To addresses.
        </Field>
        <Field name="headers" type="object">
          Up to {MAX_HEADERS} custom headers, e.g. <Code>{'{"X-Entity-Ref-ID": "order-42"}'}</Code>. Reserved headers
          are refused. See <DocLink to="custom-headers">Custom headers</DocLink>.
        </Field>
        <Field name="attachments" type="object[]">
          Up to 10 files as <Code>{'{filename, content, content_type?, content_id?}'}</Code> with base64{' '}
          <Code>content</Code>, {MAX_ATTACHMENT_MB} MB decoded in total. Set <Code>content_id</Code> to embed an image
          with <Code>cid:</Code>. See <DocLink to="attachments">Attachments</DocLink>.
        </Field>
        <Field name="tags" type="object[]">
          Up to {MAX_TAGS} <Code>{'{name, value}'}</Code> pairs for filtering and webhooks. See{' '}
          <DocLink to="tags">Tags</DocLink>.
        </Field>
      </Fields>

      <Fields title="Response" id="response">
        <Field name="id" type="integer">
          The email&apos;s id. Use it with <DocLink to="api-retrieve-email">Retrieve email</DocLink>; webhooks carry it
          too.
        </Field>
        <Field name="message_id" type="string">
          The Message-ID assigned by the mail servers.
        </Field>
        <Field name="status" type="string">
          Always <Code>accepted</Code> on success. Later statuses arrive by webhook - see{' '}
          <DocLink to="send-statuses">Email statuses</DocLink>.
        </Field>
      </Fields>

      <H2 id="errors">Errors</H2>
      <P>
        Errors return <Code>{'{"error": "<code>", "message": "..."}'}</Code>. The common ones here are{' '}
        <Code>domain_not_verified</Code>, <Code>recipient_suppressed</Code> and <Code>quota_exceeded</Code>. The full
        list is on the <DocLink to="api-errors">Errors</DocLink> page.
      </P>
      <Snippet code={ERROR_EXAMPLE} label="422" />

      <Callout type="tip">
        Every recipient in <Code>to</Code>, <Code>cc</Code> and <Code>bcc</Code> counts once against your quota. See{' '}
        <DocLink to="quotas">Limits and plans</DocLink>.
      </Callout>
    </>
  )
}

export function Examples({ fromDomain }) {
  return (
    <>
      <ExamplePanel title="Request" tabs={apiSnippets({ fromDomain })} />
      <ExamplePanel title="With attachments, tags and headers" tabs={advancedApiSnippets({ fromDomain })} />
      <ExamplePanel title="Response" code={SUCCESS_EXAMPLE} label="202" />
    </>
  )
}
