import { PUBLIC_API_URL } from '../../lib/snippets'
import { MAX_TAGS } from '../../lib/docsData'
import { Callout, Code, DocLink, H2, P, Snippet, UL } from '../ui'

export default function Tags({ fromDomain }) {
  return (
    <>
      <P>
        Tags are name/value labels you attach to an email when you send it - the kind of email, the user it belongs
        to, the feature that sent it. They come back on the email object and in every webhook, and you can list emails
        by tag.
      </P>

      <Snippet
        label="JSON"
        code={`{
  "from": "Acme <hello@${fromDomain}>",
  "to": ["customer@example.com"],
  "subject": "Reset your password",
  "html": "<p>...</p>",
  "tags": [
    { "name": "category", "value": "password_reset" },
    { "name": "user_id", "value": "u_4821" }
  ]
}`}
      />

      <H2 id="rules">Rules</H2>
      <UL>
        <li>
          Up to {MAX_TAGS} tags per email, each an object with a <Code>name</Code> and a <Code>value</Code>. Both are
          required.
        </li>
        <li>
          Names and values use only letters, digits, <Code>-</Code> and <Code>_</Code>, up to 256 characters each.
          Anything else - spaces, dots, <Code>@</Code>, colons - is refused with <Code>422 invalid_tag</Code>.
        </li>
        <li>Names are unique per email. If you send the same name twice, the last value wins.</li>
      </UL>
      <Callout type="tip">
        The character set rules out raw email addresses and URLs as values. Tag with your own ids (
        <Code>user_id: u_4821</Code>) and look the details up on your side.
      </Callout>

      <H2 id="filter-by-tag">Filter emails by tag</H2>
      <P>
        <DocLink to="api-list-emails">List emails</DocLink> takes a <Code>tag</Code> parameter: a name on its own
        matches every email carrying that tag, and <Code>name:value</Code> matches one value.
      </P>
      <Snippet
        tabs={[
          {
            label: 'By name and value',
            code: `curl "${PUBLIC_API_URL}/v1/emails?tag=category:password_reset" \\
  -H "Authorization: Bearer YOUR_API_KEY"`,
          },
          {
            label: 'By name',
            code: `curl "${PUBLIC_API_URL}/v1/emails?tag=user_id&status=bounced" \\
  -H "Authorization: Bearer YOUR_API_KEY"`,
          },
        ]}
      />
      <P>
        Combine it with the other filters such as <Code>status</Code> and <Code>since</Code>. Reading emails needs a
        full-access <DocLink to="api-keys">API key</DocLink>.
      </P>

      <H2 id="tags-in-webhooks">Tags in webhooks and logs</H2>
      <P>
        Every <DocLink to="webhooks">webhook</DocLink> event for an email includes its tags in{' '}
        <Code>data.tags</Code>, in the same <Code>{'[{name, value}]'}</Code> shape you sent. That is the easy way to route
        events in your handler - for example, only alert on bounces tagged <Code>category: password_reset</Code>.
      </P>
      <Snippet
        label="email.bounced (excerpt)"
        code={`{
  "type": "email.bounced",
  "data": {
    "id": 42,
    "subject": "Reset your password",
    "tags": [
      { "name": "category", "value": "password_reset" },
      { "name": "user_id", "value": "u_4821" }
    ],
    "status": "bounced",
    "...": "..."
  }
}`}
      />
      <P>
        Tags also appear on <DocLink to="api-retrieve-email">Retrieve email</DocLink> and on the email&apos;s details in
        your <DocLink to="send-logs">email logs</DocLink>.
      </P>

      <Callout type="note">
        Tags are an HTTP API field. Emails sent through the <DocLink to="smtp">SMTP relay</DocLink> carry no tags.
      </Callout>
    </>
  )
}
