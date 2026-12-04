import { Link } from 'react-router-dom'
import { WEBHOOK_EVENTS } from '../../lib/docsData'
import { Callout, Code, DocLink, DocTable, H2, H3, P, Snippet, Strong, UL } from '../ui'
import { SANDBOX_DOMAIN } from '../../lib/snippets'

const SUPPRESSION_EVENTS = {
  head: WEBHOOK_EVENTS.head,
  rows: WEBHOOK_EVENTS.rows.filter((r) => r[0].startsWith('suppression.')),
}

const REASONS = {
  head: ['Reason', 'Added when'],
  rows: [
    ['Bounced', 'A hard (permanent) bounce: the address does not exist or the mailbox is closed.'],
    ['Complaint', 'The recipient marked one of your emails as spam.'],
    ['Manual', 'You added the address yourself, one at a time or by import.'],
  ],
}

const SUPPRESSED_ERROR = `HTTP/1.1 422 Unprocessable Content

{
  "error": "recipient_suppressed",
  "message": "The recipient 'user@example.com' is on your suppression list."
}`

export default function Suppressions() {
  return (
    <>
      <P>
        The suppression list holds addresses Sendscape will not send to from your account. It protects your sender
        reputation: mailing addresses that bounce or complain again is the quickest way to land in spam. Find it under{' '}
        <Strong>Audience</Strong> in the sidebar, then <Strong>Suppressions</Strong>.
      </P>

      <H2 id="why-addresses-are-suppressed">Why an address is suppressed</H2>
      <DocTable head={REASONS.head} rows={REASONS.rows} />
      <P>
        Bounces and complaints are added automatically, as soon as the mail provider reports them. The list is per
        account - another Sendscape customer&apos;s suppressions never affect yours.
      </P>

      <H3 id="soft-bounces">Soft bounces are not suppressed</H3>
      <P>
        A soft (transient) bounce - a full mailbox, a message that expired in transit, a temporary refusal - says
        nothing is wrong with the address. The email is marked bounced and the <Code>email.bounced</Code> webhook fires
        with <Code>bounce.type</Code> set to <Code>Transient</Code>, but the address is not suppressed and does not
        count against your bounce rate. You can send to it again later.
      </P>
      <P>
        To see where your numbers stand, read{' '}
        <Link to="/blog/email-bounce-and-complaint-rates" className="font-medium text-accent hover:underline">what a healthy bounce and complaint rate looks like</Link>.
      </P>

      <H2 id="sending-to-a-suppressed-address">Sending to a suppressed address</H2>
      <P>
        A send to a suppressed address is refused before it leaves, with <Code>recipient_suppressed</Code>. Nothing is
        sent and no quota is used, and the attempt appears in your <DocLink to="send-logs">email log</DocLink> as
        Rejected. Over SMTP the message is refused in the same way.
      </P>
      <Snippet code={SUPPRESSED_ERROR} label="422" />
      <P>
        To test this branch of your code, send to <Code>{`suppressed@${SANDBOX_DOMAIN}`}</Code> - see{' '}
        <DocLink to="testing">Testing</DocLink>.
      </P>

      <H2 id="remove-an-address">Remove an address</H2>
      <P>
        If an address was suppressed by mistake, or the person has fixed their mailbox, remove it with the delete
        button next to it on the Suppressions page. Removing it also clears the address from the mail provider&apos;s
        list for your account, so sending works again straight away.
      </P>
      <Callout type="warning">
        Only remove an address you have reason to believe works now. If it bounces or complains again it is suppressed
        again, and repeated bounces hurt your reputation.
      </Callout>

      <H2 id="add-addresses">Add addresses yourself</H2>
      <UL>
        <li>
          <Strong>One address</Strong> - add it from the Suppressions page.
        </li>
        <li>
          <Strong>Many at once</Strong> - use <Strong>Import</Strong> and paste a list, one address per line (commas,
          semicolons and spaces also work). Imported addresses are marked Manual; ones already on the list and invalid
          addresses are counted and skipped.
        </li>
      </UL>
      <P>
        Use this to carry over a suppression list from your previous email provider before you start sending.
      </P>

      <H2 id="export">Export</H2>
      <P>
        <Strong>Export CSV</Strong> downloads the whole list, newest first, with the columns <Code>address</Code>,{' '}
        <Code>reason</Code>, <Code>detail</Code> and <Code>created_at</Code>.
      </P>

      <H2 id="webhooks">Webhooks</H2>
      <P>
        Subscribe to these <DocLink to="webhooks">webhook</DocLink> events to keep your own records in sync:
      </P>
      <DocTable head={SUPPRESSION_EVENTS.head} rows={SUPPRESSION_EVENTS.rows} />
      <P>
        How bounce and complaint rates can pause sending is covered in{' '}
        <DocLink to="deliverability">Deliverability</DocLink>.
      </P>
    </>
  )
}
