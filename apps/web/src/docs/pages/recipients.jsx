import { MAX_BATCH_MESSAGES, MAX_RECIPIENTS_PER_MESSAGE } from '../../lib/docsData'
import { Callout, Code, DocLink, DocTable, H2, P, Snippet } from '../ui'

export default function Recipients({ fromDomain }) {
  return (
    <>
      <P>
        One message can go to several people at once. <Code>to</Code>, <Code>cc</Code> and <Code>bcc</Code> each take
        a single address or an array, and <Code>reply_to</Code> sets where answers go.
      </P>

      <Snippet
        label="JSON"
        code={`{
  "from": "Acme <hello@${fromDomain}>",
  "to": ["customer@example.com"],
  "cc": ["accounts@example.com"],
  "bcc": "archive@${fromDomain}",
  "reply_to": ["support@${fromDomain}"],
  "subject": "Your invoice",
  "html": "<p>Your invoice is attached.</p>"
}`}
      />

      <H2 id="to-cc-bcc">To, CC and BCC</H2>
      <DocTable
        head={['Field', 'Who sees it']}
        rows={[
          ['to', 'The main recipients. Everyone in to and cc sees every address in both.'],
          ['cc', 'Carbon copies. Visible to every recipient, same as to.'],
          ['bcc', 'Blind copies. Delivered, but never shown to anyone else.'],
        ]}
      />
      <P>
        Each field accepts a bare address (<Code>user@example.com</Code>) or a named one (
        <Code>{'"Ana <ana@example.com>"'}</Code>), on its own or in an array. <Code>to</Code> needs at least one address.
      </P>
      <Callout type="tip">
        Sending the same email to a list of customers? Do not put them all in <Code>to</Code> - they would see each
        other. Send one message per person instead, up to {MAX_BATCH_MESSAGES} per request with{' '}
        <DocLink to="batch-sending">batch sending</DocLink>.
      </Callout>

      <H2 id="recipient-limit">Recipient limit</H2>
      <P>
        <Code>to</Code>, <Code>cc</Code> and <Code>bcc</Code> together may hold at most {MAX_RECIPIENTS_PER_MESSAGE}{' '}
        addresses. Above that, the request is refused with <Code>422 too_many_recipients</Code> (or a field validation
        error when a single field alone is over the cap) and nothing is sent.
      </P>

      <H2 id="reply-to">Reply-To</H2>
      <P>
        Set <Code>reply_to</Code> to send replies somewhere other than the <Code>from</Code> address - a common pattern
        is sending from <Code>{`no-reply@${fromDomain}`}</Code> with replies going to{' '}
        <Code>{`support@${fromDomain}`}</Code>. It takes one address or up to 10, and the addresses do not need to be
        on a verified domain. Reply-To addresses are not recipients: they do not receive the email and do not count
        toward your quota.
      </P>

      <H2 id="quota">How recipients count toward your quota</H2>
      <P>
        Every address in <Code>to</Code>, <Code>cc</Code> and <Code>bcc</Code> counts once. One email to 10 people uses
        10 of your daily and monthly quota, exactly as if you had sent 10 separate emails. When the quota runs out,
        sends return <Code>429 quota_exceeded</Code> until it resets.
      </P>
      <P>
        Refused sends use no quota, and if the mail servers return an error while sending, the quota is handed back.
        See <DocLink to="quotas">Limits and plans</DocLink> for the numbers on each plan.
      </P>

      <H2 id="suppressed-recipients">Suppressed recipients</H2>
      <P>
        Addresses that hard-bounced, complained, or that you added yourself go on your{' '}
        <DocLink to="suppressions">suppression list</DocLink>. Sendscape checks every recipient - including{' '}
        <Code>cc</Code> and <Code>bcc</Code> - before sending, and if any one of them is suppressed the whole message is
        refused:
      </P>
      <Snippet
        label="422"
        code={`{
  "error": "recipient_suppressed",
  "message": "The recipient 'old@example.com' is on your suppression list."
}`}
      />
      <P>
        Nothing is sent to the other recipients and no quota is used. The refusal shows in your{' '}
        <DocLink to="send-logs">email logs</DocLink> as <Code>rejected</Code>. Drop the address and send again, or
        remove it from the suppression list if you know it is reachable again.
      </P>
    </>
  )
}
