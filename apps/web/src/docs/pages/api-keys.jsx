import { API_KEY_PERMISSIONS } from '../../lib/docsData'
import { Callout, Code, DocLink, DocTable, H2, P, Snippet, Step, Steps, Strong, UL } from '../ui'

const AUTH_HEADER = `Authorization: Bearer ss_...`

export default function ApiKeys() {
  return (
    <>
      <P>
        API keys authenticate requests to the <DocLink to="http-api">HTTP API</DocLink> and the{' '}
        <DocLink to="mcp">MCP server</DocLink>. Every key starts with <Code>ss_</Code> and goes in the{' '}
        <Code>Authorization</Code> header as a bearer token. The SMTP relay uses separate{' '}
        <DocLink to="smtp">SMTP credentials</DocLink>.
      </P>
      <Snippet code={AUTH_HEADER} label="Header" />

      <H2 id="create-a-key">Create a key</H2>
      <Steps>
        <Step title="Open API Keys">
          In the dashboard, go to <Strong>Developers</Strong> in the sidebar, then <Strong>API Keys</Strong>, and click{' '}
          <Strong>Create key</Strong>.
        </Step>
        <Step title="Choose its access">
          Give it a name that says where it is used, then pick a permission, an optional domain and an optional
          expiry. Each is explained below.
        </Step>
        <Step title="Copy it straight away">
          The full key is shown once, when you create it. Store it in an environment variable or your secret
          manager - Sendscape keeps only a hash and cannot show it again. If you lose it, create a new key and revoke
          the old one.
        </Step>
      </Steps>
      <Callout type="warning">
        Never put an API key in browser or mobile app code. Send from your server, and keep keys out of version
        control.
      </Callout>

      <H2 id="permissions">Permissions</H2>
      <P>
        A key has one of two permissions. Use <Code>sending_access</Code> for apps that only send, so a leaked key
        cannot read your email history.
      </P>
      <DocTable head={API_KEY_PERMISSIONS.head} rows={API_KEY_PERMISSIONS.rows} />

      <H2 id="domain-binding">Restrict a key to one domain</H2>
      <P>
        Optionally bind a key to one of your domains. It can then only send from that domain and its subdomains; any
        other <Code>from</Code> address is refused with <Code>403 key_domain_mismatch</Code>. The domain does not have
        to be verified yet when you create the key, so you can set things up while DNS propagates.
      </P>
      <P>
        A bound key also sees only its own domain&apos;s mail: <Code>GET /v1/emails</Code> and the received-email
        endpoints list only that domain, and another domain&apos;s email answers <Code>404</Code>. Account-wide actions
        are out of its reach and return <Code>403 key_domain_bound</Code>: sending events (<Code>POST /v1/events/send</Code>),
        managing automations and events, and changing the{' '}
        <DocLink to="quotas" hash="custom-limit">custom sending limit</DocLink>. Use an unbound key for those.
      </P>
      <P>
        Binding is useful when several apps or clients share one account: each gets a key that can only send as its
        own domain.
      </P>

      <H2 id="expiry">Expiry</H2>
      <P>
        Keys never expire by default. To rotate on a schedule, choose an expiry of 30 days, 90 days or one year when
        you create the key. After that date requests with the key fail with <Code>401 expired_api_key</Code> - a
        distinct code from <Code>invalid_api_key</Code>, so you know to replace the key rather than hunt for a typo.
        The key list shows each key&apos;s expiry date and marks expired keys.
      </P>

      <H2 id="last-used">Last used</H2>
      <P>
        The key list shows when each key last authenticated a request. A key that says <Strong>Never used</Strong> is
        usually one that was created, pasted somewhere and forgotten - a good candidate to revoke.
      </P>

      <H2 id="revoke">Revoke a key</H2>
      <P>
        Click the revoke button next to a key. Apps using it stop working immediately, with{' '}
        <Code>401 invalid_api_key</Code>, and this cannot be undone. To rotate without downtime, create the new key,
        deploy it, then revoke the old one.
      </P>
      <P>The account owner gets an email whenever a key is created or revoked, and both show in the account activity log.</P>

      <H2 id="who-can-manage-keys">Who can manage keys</H2>
      <UL>
        <li>The account owner can see, create and revoke keys.</li>
        <li>
          <DocLink to="team">Team members</DocLink> with the Viewer role cannot see or manage API keys.
        </li>
        <li>
          A key belongs to the account, not to the person who created it - it keeps working after that person leaves
          the team. Revoke keys a departing teammate had access to.
        </li>
      </UL>

      <H2 id="errors">Authentication errors</H2>
      <DocTable
        head={['Status', 'Code', 'Fix']}
        rows={[
          ['401', 'missing_api_key', 'Send the Authorization: Bearer ss_... header.'],
          ['401', 'invalid_api_key', 'The key is wrong or was revoked. Check for typos or create a new one.'],
          ['401', 'expired_api_key', 'The key passed its expiry date. Create a new one.'],
          ['403', 'insufficient_scope', 'A sending-only key called a read endpoint. Use a full-access key.'],
          ['403', 'key_domain_mismatch', 'The from address is not on the domain the key is bound to.'],
          ['403', 'key_domain_bound', 'A domain-bound key called an account-wide endpoint (events, automations, custom sending limit). Use an unbound key.'],
        ]}
      />
      <P>
        All error codes are on the <DocLink to="api-errors">Errors</DocLink> page.
      </P>
    </>
  )
}
