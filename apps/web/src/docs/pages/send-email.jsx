import { Activity, Paperclip, Users, Webhook } from 'lucide-react'
import { SANDBOX_FROM, apiSnippets } from '../../lib/snippets'
import { ERROR_EXAMPLE, SEND_STATUSES, SUCCESS_EXAMPLE } from '../../lib/docsData'
import { Callout, Card, CardGroup, Code, DocLink, DocTable, H2, P, Snippet, Strong } from '../ui'

export default function SendEmail({ fromDomain }) {
  return (
    <>
      <P>
        Every email is one <Code>POST /v1/emails</Code> with four things: who it is from, who it is to, a subject and a
        body. This page walks through each one and what the response means. For every field and error, see the{' '}
        <DocLink to="api-send-email">Send email</DocLink> reference.
      </P>

      <Snippet tabs={apiSnippets({ fromDomain })} />

      <H2 id="from">From</H2>
      <P>
        The sender goes in <Code>from</Code>, either as a bare address or with a display name:
      </P>
      <Snippet
        tabs={[
          { label: 'Bare address', code: `"from": "hello@${fromDomain}"` },
          { label: 'With display name', code: `"from": "Acme <hello@${fromDomain}>"` },
        ]}
      />
      <P>
        The domain must be <DocLink to="verify-domain">verified</DocLink> on your account and enabled for sending. A
        verified domain also covers its subdomains, so verifying <Code>{fromDomain}</Code> lets you send from{' '}
        <Code>{`news.${fromDomain}`}</Code> with no extra setup. Any local part works - <Code>hello@</Code>,{' '}
        <Code>billing@</Code>, <Code>no-reply@</Code> - without registering it first.
      </P>
      <P>
        An unverified domain is refused with <Code>422 domain_not_verified</Code>. If your{' '}
        <DocLink to="api-keys">API key</DocLink> is bound to one domain, sending from any other returns{' '}
        <Code>403 key_domain_mismatch</Code>.
      </P>
      <P>
        <Code>from</Code> takes exactly one address. A list such as <Code>{'a@example.com,b@example.com'}</Code> is
        refused with a 422 field error on <Code>from</Code> (<Code>invalid_from</Code>). If the display name contains a
        comma or other punctuation, put it in double quotes: <Code>{`"Acme, Inc" <hello@${fromDomain}>`}</Code>.
      </P>
      <Callout type="tip">
        No domain yet? Send from <Code>{`${SANDBOX_FROM}`}</Code> to a <DocLink to="testing">sandbox address</DocLink>{' '}
        to try the API before you touch DNS.
      </Callout>

      <H2 id="to">To</H2>
      <P>
        <Code>to</Code> takes one address or an array. Everyone listed sees each other, so send one request per person
        when each recipient should get a private copy. Add <Code>cc</Code>, <Code>bcc</Code> and{' '}
        <Code>reply_to</Code> the same way - see <DocLink to="recipients">Recipients</DocLink> for the limits and how
        recipients count against your quota.
      </P>

      <H2 id="subject">Subject</H2>
      <P>
        <Code>subject</Code> is required and can be up to 255 characters.
      </P>

      <H2 id="html-and-text">HTML and plain text</H2>
      <P>
        Pass the body as <Code>html</Code>, <Code>text</Code>, or both. At least one is required - a request with
        neither returns <Code>422 missing_body</Code>. Each can be up to 512,000 characters.
      </P>
      <Snippet
        label="JSON"
        code={`{
  "from": "Acme <hello@${fromDomain}>",
  "to": ["user@example.com"],
  "subject": "Your receipt",
  "html": "<h1>Thanks for your order</h1><p>Order #42 is confirmed.</p>",
  "text": "Thanks for your order\\n\\nOrder #42 is confirmed."
}`}
      />
      <P>
        Send both when you can. Mail clients that cannot render HTML show the text part, and spam filters treat a
        message with a matching plain-text alternative as more trustworthy.
      </P>

      <H2 id="response">The response</H2>
      <P>
        A successful send returns <Code>202 Accepted</Code> right away:
      </P>
      <Snippet code={SUCCESS_EXAMPLE} label="202" />
      <P>
        <Code>accepted</Code> means Sendscape checked the message and handed it to the mail servers - not yet that it
        reached the inbox. Keep the <Code>id</Code>: it is how you look the email up later, and every webhook about this
        email carries it.
      </P>
      <P>
        Anything refused before sending returns an <Code>{'{"error": "...", "message": "..."}'}</Code> body and uses
        no quota:
      </P>
      <Snippet code={ERROR_EXAMPLE} label="422" />
      <P>
        The full list of codes is on the <DocLink to="api-errors">Errors</DocLink> page.
      </P>

      <H2 id="what-happens-next">What happens next</H2>
      <P>
        After it is accepted, the email moves through these statuses as the receiving server answers. Most go from{' '}
        <Strong>accepted</Strong> to <Strong>delivered</Strong> within seconds.
      </P>
      <DocTable {...SEND_STATUSES} />
      <P>There are three ways to follow along:</P>
      <CardGroup>
        <Card title="Webhooks" to="webhooks" icon={Webhook}>
          Get a signed POST for delivered, bounced, complained and more, as it happens.
        </Card>
        <Card title="Retrieve email" to="api-retrieve-email" icon={Activity}>
          Fetch the email by id for its current status and timestamps.
        </Card>
        <Card title="Email logs" to="send-logs" icon={Activity}>
          See every send and its delivery timeline in the dashboard.
        </Card>
        <Card title="Email statuses" to="send-statuses" icon={Activity}>
          What each status means and where to see the reason.
        </Card>
      </CardGroup>

      <H2 id="next-steps">Next steps</H2>
      <CardGroup>
        <Card title="Recipients" to="recipients" icon={Users}>
          cc, bcc, reply-to and the per-message cap.
        </Card>
        <Card title="Attachments" to="attachments" icon={Paperclip}>
          Attach files and embed inline images.
        </Card>
      </CardGroup>
    </>
  )
}
