import { Link } from 'react-router-dom'
import { Callout, Code, DocLink, DocTable, H2, P, Step, Steps, Strong, UL } from '../ui'
import { SUPPORT_EMAIL } from '../../lib/snippets'

const REJECTED_REASONS = {
  head: ['Error', 'What to do'],
  rows: [
    ['domain_not_verified', 'The from address is not on a verified domain. Finish verifying it, or send from one that is.'],
    ['recipient_suppressed', 'The address bounced or complained before. See the suppression list.'],
    ['quota_exceeded', 'You reached your daily or monthly quota. Wait for it to reset or upgrade.'],
    ['account_paused', 'Sending is paused on your account. Contact support.'],
    ['tenant_paused', 'The mail provider paused sending for reputation. Contact support.'],
    ['brand_impersonation', 'The sender name, address or domain imitates a brand such as Meta. The account is paused for review. Contact support if you are an authorised partner.'],
    ['content_blocked', 'The message looked like phishing (for example a lookalike link). The account is paused for review. Contact support.'],
  ],
}

export default function EmailNotArriving() {
  return (
    <>
      <P>Work through these steps in order. Most missing emails are explained by the first two.</P>

      <Steps>
        <Step level={2} title="Find the email in your logs">
          Open <Strong>Logs</Strong> in the dashboard and search for the recipient address. Check the date range and
          domain filter too. If there is no row at all, the request never reached Sendscape - check your app&apos;s
          logs for the API response or SMTP error. See <DocLink to="send-logs">Email logs</DocLink>.
        </Step>
        <Step level={2} title="Read its status">
          Click the row to open its details and timeline. The status tells you where the email got to - every status
          is explained on <DocLink to="send-statuses">Email statuses</DocLink>.
        </Step>
        <Step level={2} title="Act on the status">
          Use the sections below for the status you see.
        </Step>
      </Steps>

      <H2 id="rejected">Rejected</H2>
      <P>
        Sendscape refused the email before it left, so nothing was sent and no quota was used. The reason is in the
        error field:
      </P>
      <DocTable head={REJECTED_REASONS.head} rows={REJECTED_REASONS.rows} />
      <P>
        The full list of codes is on the <DocLink to="api-errors">Errors</DocLink> page.
      </P>

      <H2 id="bounced">Bounced</H2>
      <P>
        The receiving server refused the email; its reason is in the timeline. A hard bounce means the address does
        not exist or the mailbox is closed - check it for typos. It is now on your{' '}
        <DocLink to="suppressions">suppression list</DocLink>, and further sends to it are rejected. A soft bounce (a
        full mailbox, for example) is not suppressed, so you can try again later.
      </P>

      <H2 id="suppressed">Suppressed or complained</H2>
      <P>
        A complaint means the recipient marked an earlier email as spam, and the address is suppressed. If you are sure
        an address should receive mail again, remove it from the{' '}
        <DocLink to="suppressions" hash="remove-an-address">suppression list</DocLink>.
      </P>

      <H2 id="delayed">Delayed or still accepted</H2>
      <P>
        <Strong>Delayed</Strong> means the receiving server is refusing it for now - a full mailbox, greylisting or a
        busy server. The mail provider keeps retrying for up to 14 hours, then the status settles to delivered or
        bounced. <Strong>Accepted</Strong> means it is on its way; most emails move to delivered within seconds.
      </P>

      <H2 id="failed">Failed</H2>
      <P>
        The mail provider returned an error while sending. Your quota was refunded, so it is safe to send again.
      </P>

      <H2 id="delivered-but-not-in-inbox">Delivered, but not in the inbox</H2>
      <P>
        Delivered means the recipient&apos;s mail server accepted the email. If they still cannot see it, it was
        filtered after delivery:
      </P>
      <UL>
        <li>Ask them to check spam, junk, promotions and any filtering rules.</li>
        <li>
          Company mail systems sometimes quarantine mail from new senders - their IT team can release it and allow your
          domain.
        </li>
        <li>
          Check that your domain&apos;s DKIM records are verified and the MAIL FROM records are set up, and add a DMARC
          record. See <DocLink to="verify-domain">Verify a domain</DocLink>.
        </li>
        <li>
          Send a plain-text part alongside HTML, avoid link shorteners, and only email people who asked to hear from
          you. More in <DocLink to="deliverability">Deliverability</DocLink>.
        </li>
      </UL>
      <P>
        For the full list of causes, from missing authentication to content filters, read{' '}
        <Link to="/blog/why-emails-go-to-spam" className="font-medium text-accent hover:underline">why your emails are going to spam</Link>.
      </P>
      <Callout type="tip">
        Send a test to an address you control on a different provider (Gmail and Outlook, for example) to see whether
        the problem is with one recipient&apos;s mail system or with every inbox.
      </Callout>

      <H2 id="contact-support">Contact support</H2>
      <P>
        Still stuck? Email <Code>{`${SUPPORT_EMAIL}`}</Code> with the email&apos;s ID or Message-ID from its details,
        the recipient, and what you have already checked.
      </P>
    </>
  )
}
