import { Link } from 'react-router-dom'
import { Callout, Code, DocLink, DocTable, H2, OL, P, Snippet, Strong, UL } from '../ui'

const RECEIVED_EXAMPLE = `POST https://example.com/webhooks/sendscape
Sendscape-Event: email.received

{
  "type": "email.received",
  "id": "evt_9a1c...",
  "created_at": "2026-10-31T09:00:02+08:00",
  "data": {
    "id": 812,
    "object": "received_email",
    "domain": "acme.com",
    "domain_id": 3,
    "status": "received",
    "from": "jane@customer.com",
    "from_name": "Jane Doe",
    "to": ["support@acme.com"],
    "cc": [],
    "reply_to": [],
    "recipients": ["support@acme.com"],
    "subject": "Order #1042",
    "text": "Hi, my parcel has not arrived...",
    "html": "<p>Hi, my parcel has not arrived...</p>",
    "truncated": false,
    "attachments": [
      {
        "index": 0,
        "filename": "receipt.pdf",
        "content_type": "application/pdf",
        "size": 48211,
        "content_id": null,
        "inline": false,
        "download_url": "https://storage.example/inbound/.../attachments/0?X-Amz-Signature=..."
      }
    ],
    "raw_download_url": "https://storage.example/inbound/.../message.eml?X-Amz-Signature=...",
    "spam_verdict": "PASS",
    "virus_verdict": "PASS",
    "spf_verdict": "PASS",
    "dkim_verdict": "PASS",
    "dmarc_verdict": "PASS",
    "received_at": "2026-10-31T09:00:01+08:00"
  }
}`

const DROP_REASONS = {
  head: ['drop_reason', 'Why'],
  rows: [
    ['address_not_accepted', 'The domain only accepts listed addresses and this one is not on the list.'],
    ['quota_exceeded', 'Your daily or monthly quota was used up. Received mail counts the same as sent mail.'],
    ['virus', 'The virus scan failed.'],
    ['account_suspended', 'The account is suspended.'],
  ],
}

export default function Receiving() {
  return (
    <>
      <P>
        Any verified domain can also <Strong>receive</Strong> email. Mail sent to an address on the domain shows on
        the <Link to="/user/received" className="text-accent hover:underline">Received</Link> page, fires the{' '}
        <Code>email.received</Code> webhook and can be read with the API. Use it for support inboxes, reply
        handling, or turning incoming mail into tickets.
      </P>

      <Callout type="warning">
        Receiving uses an MX record on the domain itself (for example <Code>acme.com</Code>). A domain has one set of
        MX records, so once it points at Sendscape, mail for <Strong>every</Strong> address on that domain comes here,
        not to Google Workspace, Microsoft 365 or whatever mailbox provider it used before. If people already have
        mailboxes on the domain, receive on a different domain.
      </Callout>

      <H2 id="set-up">Set it up</H2>
      <OL>
        <li>Open the domain under Domains. It must already be verified.</li>
        <li>Switch on <Strong>Receiving</Strong> and confirm.</li>
        <li>
          Add the records shown under <Strong>Receiving records</Strong> at your DNS provider: one MX record, priority
          10, plus three CNAMEs if the domain sends from a region other than the one we receive in. Remove any other MX
          records on the domain.
        </li>
        <li>We check every few minutes (every 15 seconds while the page is open). The status turns to Receiving.</li>
      </OL>

      <H2 id="per-domain">Each domain on its own</H2>
      <P>Every domain on your account has its own receiving settings. Changing one never touches another.</P>
      <UL>
        <li>
          <Strong>Accepted addresses.</Strong> Every address (catch-all), or only a list such as <Code>support</Code>,{' '}
          <Code>billing</Code>. <Code>*</Code> is a wildcard: <Code>*+orders</Code> accepts <Code>shop+orders@</Code>,{' '}
          <Code>team+orders@</Code> and so on.
        </li>
        <li>
          <Strong>Webhook endpoints.</Strong> All endpoints subscribed to <Code>email.received</Code>, or only the ones
          you pick for this domain, so <Code>support.acme.com</Code> mail can go to your helpdesk and{' '}
          <Code>acme.com</Code> mail somewhere else.
        </li>
        <li>
          <Strong>Stats.</Strong> Received, flagged-as-spam and dropped counts for the last 7 and 30 days.
        </li>
      </UL>
      <P>
        A message sent to two of your domains is stored once per domain, each under that domain's own rules. A key
        bound to one domain (see <DocLink to="api-keys">API keys</DocLink>) only reads that domain's mail.
      </P>

      <H2 id="webhook">The email.received webhook</H2>
      <P>
        Subscribe an endpoint to <Code>email.received</Code> on the Webhooks page. It is signed and retried exactly like
        the other <DocLink to="webhooks">webhooks</DocLink>. The payload carries the body (each part up to 40 KB, with{' '}
        <Code>truncated: true</Code> when cut) and the attachment list. Files are not in the payload: each attachment
        has a <Code>download_url</Code>, and <Code>raw_download_url</Code> is the original <Code>.eml</Code>. These are
        signed links straight to storage, valid for one hour - download right away, or fetch the email from the API
        for fresh links.
      </P>
      <Snippet tabs={[{ label: 'email.received', code: RECEIVED_EXAMPLE }]} />
      <Callout>
        The body was written by whoever sent the email. Treat it as untrusted input: escape it before showing it, and
        never let it trigger actions on its own. Check <Code>spam_verdict</Code> and <Code>dmarc_verdict</Code> before
        trusting the sender.
      </Callout>

      <H2 id="api">Read it with the API</H2>
      <P>
        <Code>GET /v1/emails/receiving</Code> lists received mail and <Code>GET /v1/emails/receiving/{'{id}'}</Code>{' '}
        returns one email with its full stored body; attachments download from{' '}
        <Code>GET /v1/emails/receiving/{'{id}'}/attachments/{'{index}'}</Code>. See{' '}
        <DocLink to="api-received-emails">Received emails</DocLink> in the API reference.
      </P>

      <H2 id="dropped">Dropped mail</H2>
      <P>
        A message that reaches a receiving domain but is refused still gets a row with <Code>status: dropped</Code>,
        who sent it and when, but no content. No webhook fires for it.
      </P>
      <DocTable {...DROP_REASONS} />

      <H2 id="limits">Quota and retention</H2>
      <P>
        Each received message counts once against the same daily and monthly quota as sending (a message to two of your
        domains counts twice). Received mail is kept as long as your email logs. Messages up to 40 MB are accepted.
      </P>
    </>
  )
}
