import { Code2, Globe, Server, Webhook } from 'lucide-react'
import { SANDBOX_DOMAIN, apiSnippets } from '../../lib/snippets'
import { SUCCESS_EXAMPLE } from '../../lib/docsData'
import { FREE } from '../../lib/planCatalog'
import { Callout, Card, CardGroup, Code, DocLink, H2, P, Snippet, Step, Steps, Strong } from '../ui'
import { isCloud } from '../../edition'

export default function Quickstart({ fromDomain }) {
  return (
    <>
      <P>
        Three steps take you from a new account to a delivered email.
        {isCloud && <> The free plan covers {FREE.monthly} emails a month, so you can follow along without a card.</>}
      </P>

      <Steps>
        <Step level={2} title="Verify a domain">
          <P>
            Open <Strong>Domains</Strong> in the dashboard, click <Strong>Add domain</Strong> and enter the domain you
            want to send from, e.g. <Code>yourdomain.com</Code>. Publish the DNS records Sendscape shows - or let Domain
            Connect add them on supported DNS providers - then click <Strong>Check status</Strong>. Once the domain is
            verified you can send from any address on it and its subdomains.
          </P>
          <P>
            Records not showing up? See <DocLink to="verify-domain">Verify a domain</DocLink> and{' '}
            <DocLink to="domain-not-verifying">My domain is not verifying</DocLink>.
          </P>
        </Step>

        <Step level={2} title="Create an API key">
          <P>
            Go to <Strong>Developers &gt; API Keys</Strong> and click <Strong>Create key</Strong>. Keys start with{' '}
            <Code>ss_</Code> and are shown once, so copy it into an environment variable such as{' '}
            <Code>SENDSCAPE_API_KEY</Code> straight away. For an app that only sends, pick{' '}
            <Strong>sending-only</Strong> access. See <DocLink to="api-keys">API keys</DocLink>.
          </P>
        </Step>

        <Step level={2} title="Send an email">
          <P>
            Send a <Code>POST</Code> to <Code>/v1/emails</Code> with the key as a bearer token. The <Code>from</Code>{' '}
            address must be on your verified domain.
          </P>
          <Snippet tabs={apiSnippets({ fromDomain })} />
          <P>
            A <Code>202</Code> means the message was accepted for delivery. Keep the <Code>id</Code> - webhooks and{' '}
            <DocLink to="api-retrieve-email">Retrieve email</DocLink> use it.
          </P>
          <Snippet code={SUCCESS_EXAMPLE} label="202" />
        </Step>
      </Steps>

      <P>
        The message now appears under <Strong>Logs</Strong> in the dashboard with its delivery timeline. To follow it
        from your own code, add a <DocLink to="webhooks">webhook</DocLink>.
      </P>

      <Callout type="tip">
        Testing a signup flow? Send to <Code>{`delivered@${SANDBOX_DOMAIN}`}</Code> or{' '}
        <Code>{`bounced@${SANDBOX_DOMAIN}`}</Code> to simulate outcomes without real delivery. See{' '}
        <DocLink to="testing">Testing with sandbox addresses</DocLink>.
      </Callout>

      <H2 id="pick-your-stack">Pick your stack</H2>
      <P>Each quickstart uses the HTTP client or SMTP library your stack already has - there is no SDK to install.</P>
      <CardGroup cols={3}>
        <Card title="Node.js" to="send-with-nodejs" />
        <Card title="Next.js" to="send-with-nextjs" />
        <Card title="PHP" to="send-with-php" />
        <Card title="Laravel" to="send-with-laravel" />
        <Card title="Python" to="send-with-python" />
        <Card title="Django" to="send-with-django" />
        <Card title="Ruby on Rails" to="send-with-rails" />
        <Card title="Go" to="send-with-go" />
        <Card title="cURL" to="send-with-curl" />
      </CardGroup>

      <H2 id="next-steps">Next steps</H2>
      <CardGroup>
        <Card title="SMTP relay" to="smtp" icon={Server}>
          Send from any app or plugin that speaks SMTP.
        </Card>
        <Card title="Webhooks" to="webhooks" icon={Webhook}>
          Get delivered, bounced and opened events.
        </Card>
        <Card title="Domains" to="verify-domain" icon={Globe}>
          DKIM, SPF and MAIL FROM in detail.
        </Card>
        <Card title="Send email" to="api-send-email" icon={Code2}>
          Every field of <Code>POST /v1/emails</Code>.
        </Card>
      </CardGroup>
    </>
  )
}
