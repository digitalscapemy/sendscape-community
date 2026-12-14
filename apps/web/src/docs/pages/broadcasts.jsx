import { Link } from 'react-router-dom'
import { FREE } from '../../lib/planCatalog'
import { MERGE_TAGS } from '../../lib/docsData'
import { Code, DocTable, H2, P, Step, Steps, UL } from '../ui'
import { isCloud } from '../../edition'

export default function Broadcasts() {
  return (
    <>
      <P>
        Broadcasts send one email to your whole audience - newsletters, promos, announcements. Everything happens in
        the dashboard (no API needed): build your list under{' '}
        <Link to="/user/contacts" className="text-accent hover:underline">Contacts</Link>, compose and send under{' '}
        <Link to="/user/broadcasts" className="text-accent hover:underline">Broadcasts</Link>.
      </P>
      <Steps>
        <Step level={2} title="Add your contacts">
          Add contacts one by one or import a CSV (a header row with an email column is enough - name columns are
          picked up automatically, and every other column becomes a custom property like <Code>city</Code> or{' '}
          <Code>plan</Code>). Organize them with your own groups like &ldquo;FB Leads&rdquo; or
          &ldquo;Customers&rdquo;, or build a segment - a saved rule such as &ldquo;city is London and not
          in group Customers&rdquo; that is evaluated live every time you send.
        </Step>
        <Step level={2} title="Compose, preview, test">
          Pick a from-address on one of your verified domains, then write in the rich-text editor - or paste your own
          HTML. Personalise with merge tags (<Code>{'{{first_name|there}}'}</Code>, or any property key) from the
          Insert tag menu. <em>Preview</em> shows exactly what one real contact will receive; <em>Send test</em>{' '}
          delivers it to your own inbox, marked <Code>[TEST]</Code>, with the unsubscribe link disarmed. Target all
          contacts, groups or a segment - the live counter shows exactly how many people will receive it.
        </Step>
        <Step level={2} title="Send now or schedule">
          Send immediately, or pick a date and time (5 minutes to 30 days out, in your account&apos;s timezone). A
          scheduled broadcast can be cancelled back to a draft any time before it fires. Sending runs in the
          background at a safe pace; the broadcast page shows live progress and a per-recipient list with real
          delivery statuses - Delivered, Bounced, Complained - as receiving servers report back.
        </Step>
      </Steps>

      <H2 id="merge-tags">Merge tags</H2>
      <DocTable {...MERGE_TAGS} />
      <P className="mt-3">
        Tags work in the subject and the body. Contact values are HTML-escaped in the body, so a name like{' '}
        <Code>{'<b>Ana</b>'}</Code> shows as text rather than becoming markup; a fallback is your own template and is
        left as written. An unknown tag with no fallback renders as nothing, never as raw braces.
      </P>
      {isCloud && (
        <P className="mt-3">
          A merge tag cannot decide where a link goes. A broadcast with a tag in a link or image address before the
          domain - such as <Code>{'<a href="{{url}}">'}</Code> or <Code>{'https://{{shop}}.example.com'}</Code> - is
          refused when you send or schedule it. Write the full address and put the tag after the domain instead:{' '}
          <Code>{'https://yourshop.com/?id={{id}}'}</Code>.
        </P>
      )}

      <H2 id="unsubscribe">Unsubscribe, handled for you</H2>
      <P>
        Every broadcast automatically carries an unsubscribe footer link and the one-click unsubscribe header that
        Gmail and Yahoo require from bulk senders - there is nothing to configure (see the{' '}
        <Link to="/blog/gmail-yahoo-bulk-sender-requirements" className="font-medium text-accent hover:underline">Gmail and Yahoo bulk sender requirements</Link>).
        When someone unsubscribes, future broadcasts skip them automatically, but they still receive your transactional email (receipts, OTPs) -
        unsubscribes and the suppression list are deliberately separate. A recipient who marks a broadcast as spam is
        unsubscribed automatically too.
      </P>

      <H2 id="rules">Rules of the road</H2>
      <UL>
        <li>Broadcasts go only to subscribed contacts, deduplicated across groups.</li>
        <li>
          Every broadcast goes out in waves - 50 recipients, then 100, 200, 1,000 and 5,000, then the rest - and waits
          a few minutes after each wave for its bounces. A clean list carries on by itself. If the first waves bounce
          or draw complaints well above a healthy list, the broadcast pauses: the rest stays queued, and you resume it
          (the waves start again from 50) or stop it from the broadcast page.
        </li>
        <li>
          A test send is a real email through your domain: it counts like any send for reputation and uses one
          unit of your transactional quota per address, but writes no recipient row and never spends the free-tier
          broadcast cap.
        </li>
        <li>
          If you hold more contacts than your marketing plan allows (for example after a downgrade), adding contacts
          and sending broadcasts pause until you upgrade or trim the list - contacts are never deleted.
        </li>
        {isCloud && (
          <li>
            The free marketing tier sends up to {FREE.broadcasts} broadcast emails per month and adds a small &ldquo;Sent with
            Sendscape&rdquo; line to the footer - both lifted on paid marketing plans.
          </li>
        )}
      </UL>
    </>
  )
}
