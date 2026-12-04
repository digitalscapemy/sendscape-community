import { LOG_RETENTION_DAYS } from '../../lib/docsData'
import { Callout, Code, DocLink, DocTable, H2, H3, P, Strong, UL } from '../ui'

const FILTERS = {
  head: ['Tab', 'Shows'],
  rows: [
    ['All', 'Every email, newest first.'],
    ['Accepted', 'Accepted and still on its way, including Delayed.'],
    ['Delivered', 'Confirmed by the receiving server.'],
    ['Bounced', 'Refused by the receiving server - hard and soft bounces.'],
    ['Complained', 'Marked as spam by the recipient.'],
    ['Failed', 'Failed at the mail provider, plus Rejected - refused by Sendscape before sending.'],
  ],
}

const CSV_COLUMNS =
  'id, message_id, status, from, to, cc, bcc, reply_to, subject, tags, channel, error, created_at, last_event_at, bounce_type, opened_at, clicked_at, open_count, click_count'

export default function SendLogs() {
  return (
    <>
      <P>
        Every email you send - through the API, the SMTP relay or a broadcast - gets a row in the email log with its
        current status and delivery timeline. Open it from <Strong>Logs</Strong> in the dashboard sidebar.
      </P>

      <H2 id="filters">Filter and search</H2>
      <P>Narrow the list with the status tabs, then combine them with the other filters:</P>
      <DocTable head={FILTERS.head} rows={FILTERS.rows} />
      <UL>
        <li>
          <Strong>Domain</Strong> - only emails sent from one of your domains.
        </li>
        <li>
          <Strong>Date range</Strong> - a preset or a custom from/to range; both days are included.
        </li>
        <li>
          <Strong>Search</Strong> - matches the recipient address, including partial matches such as{' '}
          <Code>@example.com</Code>.
        </li>
      </UL>
      <P>
        The filters are kept in the page URL, so a reload or a shared link opens the same view. What each status
        means is on the <DocLink to="send-statuses">Email statuses</DocLink> page.
      </P>

      <H2 id="details">Email details and timeline</H2>
      <P>Click any row to open its details: status, recipients (To, Cc, Bcc), tags, sender, subject, channel, Message-ID, the error if there was one, and when it was sent.</P>
      <P>Below that is the timeline - every event the mail servers reported for the message, oldest first:</P>
      <UL>
        <li>
          <Strong>Delivered</Strong> - the receiving server took the message.
        </li>
        <li>
          <Strong>Delayed</Strong> - temporarily refused; the mail provider is retrying.
        </li>
        <li>
          <Strong>Bounced</Strong> and <Strong>Complained</Strong> - with the receiving server&apos;s reason.
        </li>
        <li>
          <Strong>Opened</Strong> and <Strong>Clicked</Strong> - one entry per open or click, when{' '}
          <DocLink to="tracking">tracking</DocLink> is on for the domain. The details also show the open and click
          counts and when the first of each happened.
        </li>
      </UL>
      <Callout type="tip">
        To get the same events pushed to your server as they happen, set up <DocLink to="webhooks">webhooks</DocLink>.
        To read logs from code, use <DocLink to="api-list-emails">List emails</DocLink> and{' '}
        <DocLink to="api-retrieve-email">Retrieve email</DocLink>.
      </Callout>

      <H2 id="export">Export to CSV</H2>
      <P>
        Click <Strong>Export CSV</Strong> to download the emails that match your current filters, newest first. One
        export holds up to 100,000 rows - narrow the date range or filters to export more in parts. The file has these
        columns:
      </P>
      <P>
        <Code>{CSV_COLUMNS}</Code>
      </P>
      <P>
        Lists of addresses and tags are separated with semicolons, and tags are written as <Code>name=value</Code>.
      </P>

      <H2 id="retention">How long logs are kept</H2>
      <P>
        Logs are kept for {LOG_RETENTION_DAYS.free} days on the Free plan and {LOG_RETENTION_DAYS.paid} days on paid
        plans. Older rows are deleted automatically, so export anything you need to keep longer. After a downgrade, the
        shorter window applies from the next cleanup.
      </P>

      <H2 id="sandbox-and-stats">Test sends</H2>
      <H3 id="sandbox-rows">Sandbox sends</H3>
      <P>
        Emails to <DocLink to="testing">sandbox addresses</DocLink> appear in the log like any other email, so you can
        check your integration end to end. They never leave Sendscape, and they are left out of the overview stats and
        your bounce and complaint rates.
      </P>
      <H3 id="rejected-rows">Rejected sends</H3>
      <P>
        A send that Sendscape refused - an unverified domain, a suppressed recipient, an exhausted quota - is logged
        as <Strong>Rejected</Strong> with the reason in its error, under the Failed tab. Nothing was sent and no quota
        was used.
      </P>
    </>
  )
}
