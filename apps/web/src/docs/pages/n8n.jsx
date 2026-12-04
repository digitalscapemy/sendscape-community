import { Link } from 'react-router-dom'
import { SANDBOX_DOMAIN, n8nSnippets } from '../../lib/snippets'
import { DocLink, H2, P, Snippet, Strong, UL } from '../ui'

export default function N8n({ fromDomain, smtpUsername }) {
  return (
    <>
      <P>
        Use Sendscape in an n8n workflow with built-in nodes - no custom node required. Either the HTTP Request node
        with an API key, or the Send Email node with an SMTP credential.
      </P>
      <Snippet tabs={n8nSnippets({ fromDomain, username: smtpUsername })} />

      <H2 id="which-node">HTTP Request or Send Email?</H2>
      <UL>
        <li>
          <Strong>HTTP Request node</Strong> - calls the <DocLink to="api-send-email">send email API</DocLink>. The
          response carries the email&apos;s id, so a later node can store it or look up its status. Use it when you
          want tags, attachments or <DocLink to="batch-sending">batches</DocLink>.
        </li>
        <li>
          <Strong>Send Email node</Strong> - sends over the <DocLink to="smtp">SMTP relay</DocLink> on port 587 with
          STARTTLS. The simplest option when a workflow just needs to email someone.
        </li>
      </UL>

      <H2 id="before-you-start">Before you start</H2>
      <UL>
        <li>
          <DocLink to="verify-domain">Verify the domain</DocLink> you send from - the from address must be on a
          verified domain.
        </li>
        <li>
          Create an <DocLink to="api-keys">API key</DocLink> for the HTTP Request node, or an SMTP credential for the
          Send Email node. Both are shown once, so paste them straight into an n8n credential.
        </li>
        <li>
          Test with a <DocLink to="testing">sandbox address</DocLink> such as {`delivered@${SANDBOX_DOMAIN}`} before
          pointing the workflow at real recipients.
        </li>
      </UL>

      <H2 id="tips">Tips for workflows</H2>
      <UL>
        <li>
          Use n8n expressions in the JSON body - for example a recipient from a previous node - but keep the from
          address fixed to your verified domain.
        </li>
        <li>
          If the workflow can retry, send an <DocLink to="api-idempotency">Idempotency-Key</DocLink> header built from
          a stable value such as the order id, so a retry never sends the email twice.
        </li>
        <li>
          Bounced and complained recipients are suppressed automatically; check the{' '}
          <DocLink to="send-logs">send log</DocLink> when a workflow email does not arrive.
        </li>
      </UL>
      <P>
        Running an SMTP-only tool instead? The <Link to="/smtp-relay" className="text-accent hover:underline">SMTP relay</Link>{' '}
        page covers the settings for any app.
      </P>
    </>
  )
}
