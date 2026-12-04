import { WEBHOOK_EVENTS } from '../../lib/docsData'
import { Callout, Code, DocLink, DocTable, H2, P, Snippet, Step, Steps, Strong, UL } from '../ui'

const TRACKING_EVENTS = {
  head: WEBHOOK_EVENTS.head,
  rows: WEBHOOK_EVENTS.rows.filter(([event]) => event === 'email.opened' || event === 'email.clicked'),
}

export default function Tracking({ fromDomain }) {
  return (
    <>
      <P>
        Sendscape can tell you when a recipient opens an email or clicks a link in it. Tracking is set per sending
        domain and is <Strong>off by default</Strong> - adding a pixel and rewriting links in transactional mail is
        your call to make.
      </P>

      <H2 id="how-it-works">How it works</H2>
      <UL>
        <li>
          <Strong>Opens.</Strong> A tiny transparent image is added to the HTML body. When the recipient&apos;s mail
          client loads it, an open is recorded. Plain-text emails cannot be tracked for opens.
        </li>
        <li>
          <Strong>Clicks.</Strong> Links in the email are rewritten to pass through a tracking redirect, which records
          the click and sends the recipient on to the original URL. To leave one link untouched (an unsubscribe or
          a sign-in link, for example), add <Code>data-no-track</Code> to its <Code>{'<a>'}</Code> tag. This works on
          API sends and broadcasts; over SMTP the message body is passed through as written.
        </li>
      </UL>

      <H2 id="turn-on-tracking">Turn tracking on</H2>
      <Steps>
        <Step title="Open your domain">
          In the dashboard, go to <Strong>Domains</Strong> and select the sending domain.
        </Step>
        <Step title="Toggle opens, clicks or both">
          In the <Strong>Open and click tracking</Strong> section, switch on <Strong>Track opens</Strong>,{' '}
          <Strong>Track clicks</Strong>, or both. Team members need permission to edit domains to change these.
        </Step>
        <Step title="Send">
          The setting applies from the next email you send from that domain, over the API or SMTP. Emails already
          sent are not changed.
        </Step>
      </Steps>
      <P>
        Sends from a subdomain use the settings of the verified domain they fall under, so turning tracking on for{' '}
        <Code>{fromDomain}</Code> also covers <Code>{`news.${fromDomain}`}</Code> unless you verified that subdomain
        separately.
      </P>

      <H2 id="webhooks">Webhooks</H2>
      <P>
        Subscribe a <DocLink to="webhooks">webhook endpoint</DocLink> to <Code>email.opened</Code> and{' '}
        <Code>email.clicked</Code> to hear about engagement as it happens. Each open and each click is its own event.
      </P>
      <DocTable {...TRACKING_EVENTS} />
      <Snippet
        label="email.clicked (excerpt)"
        code={`{
  "type": "email.clicked",
  "data": {
    "id": 42,
    "subject": "Your receipt",
    "status": "delivered",
    "opened_at": "2026-09-07T02:21:40+00:00",
    "clicked_at": "2026-09-07T02:22:05+00:00",
    "open_count": 1,
    "click_count": 1,
    "...": "...",
    "click": {
      "link": "https://${fromDomain}/orders/42",
      "ip": "203.0.113.7",
      "user_agent": "Mozilla/5.0 ...",
      "timestamp": "2026-09-07T02:22:05.000Z",
      "bot": false
    }
  }
}`}
      />

      <H2 id="bot-flag">The bot flag</H2>
      <P>
        Security scanners and link checkers often open emails and follow links before a person does. Every open and
        click event carries <Code>bot</Code>: <Code>true</Code> when the mail provider judges it likely automated,{' '}
        <Code>false</Code> when not, and <Code>null</Code> when it gave no verdict. Filter on it before you treat an
        event as a human action - for example, before marking a lead as engaged.
      </P>

      <H2 id="counters">Counters on the email</H2>
      <P>
        The email object from <DocLink to="api-retrieve-email">Retrieve email</DocLink>,{' '}
        <DocLink to="api-list-emails">List emails</DocLink> and every webhook carries four engagement fields:
      </P>
      <DocTable
        head={['Field', 'Meaning']}
        rows={[
          ['opened_at', 'When the email was first opened, or null.'],
          ['clicked_at', 'When a link was first clicked, or null.'],
          ['open_count', 'How many opens have been recorded.'],
          ['click_count', 'How many clicks have been recorded.'],
        ]}
      />
      <P>
        The counters include events flagged as bots. Opens and clicks also appear on the email&apos;s timeline in your{' '}
        <DocLink to="send-logs">email logs</DocLink>.
      </P>

      <H2 id="caveats">Caveats</H2>
      <UL>
        <li>
          <Strong>Image proxies.</Strong> Some mail apps download images on the recipient&apos;s behalf - Apple Mail
          Privacy Protection loads them as soon as the email arrives, and Gmail fetches them through its own proxy. That
          can record opens nobody made, and the IP and user agent belong to the proxy rather than the reader.
        </li>
        <li>
          <Strong>Blocked images.</Strong> When a client blocks images, a real open is not recorded at all. Treat open
          rates as a trend, not an exact count.
        </li>
        <li>
          <Strong>Rewritten links.</Strong> Hovering a tracked link shows the redirect address, not your URL. Clicks are
          the more reliable signal of the two.
        </li>
        <li>
          <Strong>Privacy.</Strong> Tracking records when and from where people read your email. Mention it in your
          privacy policy, and consider leaving it off for domains that send sensitive mail such as password resets.
        </li>
      </UL>

      <Callout type="note">
        Opens and clicks are not simulated for <DocLink to="testing">sandbox addresses</DocLink>. Send a real email to
        yourself to try tracking.
      </Callout>
    </>
  )
}
