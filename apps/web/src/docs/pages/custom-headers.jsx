import { MAX_HEADERS } from '../../lib/docsData'
import { Callout, Code, DocLink, DocTable, H2, H3, P, Snippet, UL } from '../ui'

export default function CustomHeaders({ fromDomain }) {
  return (
    <>
      <P>
        Pass your own email headers in the <Code>headers</Code> object, as header name to value. They are added to the
        message exactly as given.
      </P>

      <Snippet
        label="JSON"
        code={`{
  "from": "Acme <hello@${fromDomain}>",
  "to": ["customer@example.com"],
  "subject": "Order 42 has shipped",
  "html": "<p>...</p>",
  "headers": {
    "X-Entity-Ref-ID": "order-42-shipped",
    "List-Unsubscribe": "<https://${fromDomain}/unsubscribe?u=4821>, <mailto:unsubscribe@${fromDomain}>"
  }
}`}
      />

      <H2 id="common-headers">Common headers</H2>
      <H3 id="x-entity-ref-id">X-Entity-Ref-ID</H3>
      <P>
        Gmail groups emails with the same subject into one thread. A unique <Code>X-Entity-Ref-ID</Code> per email
        keeps notifications like &quot;Your order has shipped&quot; from collapsing into an old conversation.
      </P>
      <H3 id="list-unsubscribe">List-Unsubscribe</H3>
      <P>
        <Code>List-Unsubscribe</Code> is allowed, so a transactional or product email can carry your own unsubscribe
        link (an <Code>https:</Code> URL, a <Code>mailto:</Code> address, or both). The one-click companion header{' '}
        <Code>List-Unsubscribe-Post</Code> is reserved: <DocLink to="broadcasts">Broadcasts</DocLink> add both headers
        automatically and handle the unsubscribe for you.
      </P>

      <H2 id="rules">Rules</H2>
      <UL>
        <li>
          Up to {MAX_HEADERS} custom headers per email. <Code>headers</Code> must be an object of{' '}
          <Code>{'"Name": "value"'}</Code> pairs, not an array.
        </li>
        <li>Names use printable ASCII without spaces or colons, up to 126 characters - letters, digits and hyphens in practice.</li>
        <li>
          Values are a single line of up to 995 characters. Line breaks and other control characters are collapsed
          into spaces, and non-ASCII text is encoded for you.
        </li>
        <li>A header with an empty value is dropped.</li>
      </UL>

      <H2 id="reserved-headers">Reserved headers</H2>
      <P>
        Headers that address, identify or structure the message belong to Sendscape and the mail servers. Setting one
        is refused with <Code>422 invalid_header</Code> - use the matching request field instead.
      </P>
      <DocTable
        head={['Header', 'Use instead']}
        rows={[
          ['From, Sender, Return-Path', 'from'],
          ['To, Cc, Bcc', 'to, cc, bcc'],
          ['Reply-To', 'reply_to'],
          ['Subject', 'subject'],
          ['Date, Message-ID', 'Set by the mail servers'],
          ['MIME-Version, Content-Type, Content-Transfer-Encoding, Content-Disposition, Content-ID', 'html, text and attachments'],
          ['DKIM-Signature, Received, Authentication-Results', 'Added in transit'],
          ['List-Unsubscribe-Post', 'Broadcasts'],
        ]}
      />
      <P>
        Names are matched without regard to case, so <Code>reply-to</Code> is refused the same as{' '}
        <Code>Reply-To</Code>. Headers reserved by the mail provider itself are refused too.
      </P>

      <Callout type="note">
        <Code>invalid_header</Code> also covers a malformed name or a list instead of an object, and its{' '}
        <Code>message</Code> names the header at fault. More than {MAX_HEADERS} headers, or a value over 995
        characters, fails as a field validation error. See <DocLink to="api-errors">Errors</DocLink>.
      </Callout>
    </>
  )
}
