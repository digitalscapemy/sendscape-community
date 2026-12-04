import { Link } from 'react-router-dom'
import { Code, H2, P, UL } from '../ui'

export default function Deliverability() {
  return (
    <>
      <P>
        When an email hard-bounces or the recipient marks it as spam, that address is automatically added to your
        suppression list. Later sends to it are rejected with <Code>recipient_suppressed</Code> instead of being
        silently dropped, so your logs stay honest. Soft bounces (a full inbox, a temporary server problem) are logged
        but never suppressed. Review and manage the list under{' '}
        <Link to="/user/suppressions" className="text-accent hover:underline">Suppressions</Link>.
      </P>
      <H2 id="thresholds">Sending thresholds</H2>
      <P>
        Keep your hard-bounce rate below 4% and your complaint rate below 0.08%. Going over either one (measured after
        50 sends, and never on a single complaint) puts the account under review: sending continues while we look at it,
        and you get an email with what to fix. Sending pauses automatically only above 5% bounces or 0.1% complaints on
        at least 1,000 sends, or at any volume once complaints reach 1% with at least 5 of them. A paused account can still sign in to the dashboard; only sending stops.
      </P>
      <H2 id="list-hygiene">List hygiene</H2>
      <P>Keeping your rates healthy is mostly list hygiene:</P>
      <UL>
        <li>Send only to recipients who opted in - never to purchased or scraped lists.</li>
        <li>Remove addresses that have not engaged in months before large sends.</li>
        <li>Include a plain-text part alongside your HTML.</li>
        <li>Use a subdomain (like mail.yourdomain.com) for transactional mail to isolate reputation.</li>
        <li>
          Broadcasts count toward the same bounce and complaint rates - a spam complaint on a newsletter hurts your
          account exactly like one on a receipt (and auto-unsubscribes that contact).
        </li>
      </UL>
      <P>
        Authentication matters as much as list hygiene: mailbox providers check that your domain signs its mail. See{' '}
        <Link to="/blog/spf-dkim-dmarc-explained" className="font-medium text-accent hover:underline">how SPF, DKIM and DMARC work together</Link>, and{' '}
        <Link to="/blog/why-emails-go-to-spam" className="font-medium text-accent hover:underline">why emails go to spam and how to fix it</Link>.
      </P>
    </>
  )
}
