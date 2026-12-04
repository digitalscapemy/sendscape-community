import { Activity, Code2, Globe, KeyRound, Mail, Megaphone, Server, Webhook } from 'lucide-react'
import { PUBLIC_API_URL, SMTP_HOST, apiSnippets } from '../../lib/snippets'
import { Card, CardGroup, Code, DocLink, H2, P, Snippet } from '../ui'

export default function Introduction({ fromDomain }) {
  return (
    <>
      <P>
        Sendscape sends email for your product two ways: a REST API at <Code>{PUBLIC_API_URL}</Code> and a drop-in SMTP
        relay at <Code>{SMTP_HOST}</Code>. Both run every message through the same checks - verified domain, suppression
        list, quota - and both show up in the same logs and webhooks. Newsletters run from the same account with{' '}
        <DocLink to="broadcasts">Broadcasts</DocLink>.
      </P>

      <Snippet tabs={apiSnippets({ fromDomain })} />

      <H2 id="get-started">Get started</H2>
      <CardGroup>
        <Card title="Quickstart" to="quickstart" icon={Mail}>
          Verify a domain, create an API key and send your first email.
        </Card>
        <Card title="API Reference" to="http-api" icon={Code2}>
          Endpoints, request fields, errors and limits.
        </Card>
      </CardGroup>

      <H2 id="quickstarts">Quickstarts</H2>
      <P>Pick your stack. No SDK to install - every example uses the HTTP client or SMTP library you already have.</P>
      <CardGroup cols={3}>
        <Card title="Node.js" to="send-with-nodejs" />
        <Card title="Next.js" to="send-with-nextjs" />
        <Card title="PHP" to="send-with-php" />
        <Card title="Laravel" to="send-with-laravel" />
        <Card title="Python" to="send-with-python" />
        <Card title="Django" to="send-with-django" />
        <Card title="Ruby on Rails" to="send-with-rails" />
        <Card title="Go" to="send-with-go" />
        <Card title="SMTP" to="smtp" />
      </CardGroup>

      <H2 id="explore">Explore</H2>
      <CardGroup>
        <Card title="Domains" to="verify-domain" icon={Globe}>
          DKIM, SPF and MAIL FROM records, or one click with Domain Connect.
        </Card>
        <Card title="API keys" to="api-keys" icon={KeyRound}>
          Full or sending-only access, bound to a domain, with an expiry.
        </Card>
        <Card title="Webhooks" to="webhooks" icon={Webhook}>
          Signed callbacks for delivered, bounced, opened and more.
        </Card>
        <Card title="Email logs" to="send-logs" icon={Activity}>
          Every send with its delivery timeline.
        </Card>
        <Card title="Broadcasts" to="broadcasts" icon={Megaphone}>
          Newsletters with contacts, segments and merge tags.
        </Card>
        <Card title="SMTP relay" to="smtp" icon={Server}>
          Host, port and credentials for any SMTP client.
        </Card>
      </CardGroup>
    </>
  )
}
