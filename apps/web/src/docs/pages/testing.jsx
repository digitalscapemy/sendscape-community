import { PUBLIC_API_URL, SANDBOX_DOMAIN, SANDBOX_FROM } from '../../lib/snippets'
import { SANDBOX_ADDRESSES } from '../../lib/docsData'
import { Callout, Code, DocLink, DocTable, H2, P, Snippet, Strong, UL } from '../ui'

function sandboxSnippets(fromDomain) {
  const endpoint = `${PUBLIC_API_URL}/v1/emails`
  const body = (from) => `{
    "from": "${from}",
    "to": ["delivered@${SANDBOX_DOMAIN}"],
    "subject": "Sandbox test",
    "text": "This never leaves Sendscape."
  }`

  return [
    {
      label: 'Before you verify a domain',
      code: `curl -X POST ${endpoint} \\
  -H "Authorization: Bearer YOUR_API_KEY" \\
  -H "Content-Type: application/json" \\
  -d '${body(SANDBOX_FROM)}'`,
    },
    {
      label: 'From your domain',
      code: `curl -X POST ${endpoint} \\
  -H "Authorization: Bearer YOUR_API_KEY" \\
  -H "Content-Type: application/json" \\
  -d '${body(`hello@${fromDomain}`)}'`,
    },
  ]
}

export default function Testing({ fromDomain }) {
  return (
    <>
      <P>
        Send to an address at <Code>{`${SANDBOX_DOMAIN}`}</Code> and Sendscape runs the whole pipeline - validation, the
        log entry, status changes and webhooks - but never delivers anything. Use it in development, in CI and to test
        how your app handles bounces and complaints.
      </P>

      <Snippet tabs={sandboxSnippets(fromDomain)} />

      <H2 id="sandbox-addresses">Sandbox addresses</H2>
      <P>Each address simulates one outcome:</P>
      <DocTable {...SANDBOX_ADDRESSES} />
      <P>
        Add a label after a <Code>+</Code> to tell test runs apart, such as{' '}
        <Code>{`delivered+signup@${SANDBOX_DOMAIN}`}</Code>. The outcome is the same; the label shows in your logs and
        webhooks. Any other mailbox on the sandbox domain is refused with <Code>422 invalid_sandbox_address</Code>.
      </P>

      <H2 id="sender">Which sender to use</H2>
      <P>
        From any <DocLink to="verify-domain">verified domain</DocLink> on your account, sandbox sends work like real
        ones. Before you have a domain, send from <Code>{`${SANDBOX_FROM}`}</Code> - it is accepted only when every
        recipient is a sandbox address, so nothing sent from it can reach a real inbox.
      </P>

      <H2 id="rules">Rules</H2>
      <UL>
        <li>
          A message is either all sandbox or all real. Mixing a sandbox address with a real one in <Code>to</Code>,{' '}
          <Code>cc</Code> or <Code>bcc</Code> is refused with <Code>422 sandbox_mixed_recipients</Code>.
        </li>
        <li>
          With several sandbox addresses in one message, the most severe outcome wins: suppressed, then complained,
          then bounced, then delivered.
        </li>
        <li>
          Sandbox addresses work on <DocLink to="batch-sending">batch sends</DocLink> and over the{' '}
          <DocLink to="smtp">SMTP relay</DocLink> too.
        </li>
      </UL>

      <H2 id="what-is-not-affected">What sandbox sends do not touch</H2>
      <UL>
        <li>
          <Strong>Quota.</Strong> Sandbox sends never reach the mail servers and cost nothing, on any plan.
        </li>
        <li>
          <Strong>Reputation.</Strong> Simulated bounces and complaints do not count toward your bounce or complaint
          rate.
        </li>
        <li>
          <Strong>Suppression list.</Strong> <Code>bounced@</Code> and <Code>complained@</Code> do not add anything to
          your <DocLink to="suppressions">suppression list</DocLink>.
        </li>
      </UL>

      <H2 id="webhooks">Webhooks still fire</H2>
      <P>
        Sandbox emails produce the same <DocLink to="webhooks">webhook</DocLink> events as real ones -{' '}
        <Code>email.sent</Code>, then <Code>email.delivered</Code>, <Code>email.bounced</Code> or{' '}
        <Code>email.complained</Code> - signed the same way, so you can test your handler end to end. They also appear
        in your <DocLink to="send-logs">email logs</DocLink>, marked as sandbox so they never look like real traffic.
      </P>
      <Callout type="note">
        Opens and clicks are not simulated. To test <Code>email.opened</Code> and <Code>email.clicked</Code>, send a
        real email to yourself from a domain with <DocLink to="tracking">tracking</DocLink> turned on.
      </Callout>
    </>
  )
}
