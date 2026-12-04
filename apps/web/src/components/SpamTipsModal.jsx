import { CircleAlert, CircleCheck, Info } from 'lucide-react'
import { Button, Modal } from './ui'
import CopyableMono from './CopyableMono'

// What this domain's own setup says about inbox placement, worst first.
// Built only from fields the domain page already has - no extra fetch.
function checksFor(domain) {
  const checks = [
    domain.verification_status === 'verified'
      ? { ok: true, title: 'DKIM signing is verified', body: `Mail is signed by ${domain.domain}.` }
      : {
          ok: false,
          title: 'DKIM is not verified yet',
          body: 'Unsigned mail is the fastest way to the spam folder. Add the DKIM records on the domain page and wait for Verified.',
        },
    domain.mail_from_status === 'success'
      ? { ok: true, title: 'Return-Path is on your domain', body: `Inboxes show "mailed-by ${domain.mail_from_domain}" and SPF aligns.` }
      : {
          ok: false,
          title: 'Return-Path records are missing',
          body: 'Without the MX and TXT records on your Return-Path, SPF does not align with your domain and DMARC can fail.',
        },
  ]

  if (domain.track_opens) {
    checks.push({
      ok: null,
      title: 'Open tracking is on',
      body: 'The tracking pixel is a small spam signal, especially on cold domains. Turn it off for transactional mail if you do not need it.',
    })
  }

  return checks
}

const TIPS = [
  {
    title: 'Warm up a new domain',
    body: 'Gmail and Outlook do not trust a domain with no sending history. Start with tens of emails a day to people who expect them, and grow over one to two weeks. Never start with a large blast.',
  },
  {
    title: 'Send like a real sender',
    body: 'Use a real From name and address (not "Test" or noreply@ for marketing), a specific subject line, and a full message. Words like [TEST], ALL CAPS, lots of links or a single big image look like spam.',
  },
  {
    title: 'Only email people who asked',
    body: 'Purchased or scraped lists produce bounces and complaints, and complaints above 0.1% hurt every future send. Remove addresses that bounce or never open.',
  },
  {
    title: 'Make unsubscribing easy',
    body: 'Broadcasts already carry a one-click unsubscribe. For your own newsletters sent through the API, add a List-Unsubscribe header - people who cannot unsubscribe click "Report spam" instead.',
  },
  {
    title: 'Have a real website on the domain',
    body: 'A domain with no website, or one registered days ago, looks suspicious to filters.',
  },
  {
    title: 'Ask early recipients to rescue you',
    body: 'Clicking "Not spam" and replying to your email teaches Gmail that the mail is wanted.',
  },
]

export default function SpamTipsModal({ open, onClose, domain, dmarc = null }) {
  const checks = checksFor(domain)

  return (
    <Modal open={open} onClose={onClose} title="Emails going to spam?" size="lg">
      <p className="text-sm text-muted">
        Inbox placement is decided by your authentication, your domain's reputation and the email itself. Start
        with what this domain's setup shows.
      </p>

      <ul className="mt-4 space-y-2">
        {checks.map((c) => (
          <li key={c.title} className="flex items-start gap-2.5 rounded-lg border border-border bg-bg px-3 py-2.5">
            {c.ok === true ? (
              <CircleCheck className="mt-0.5 h-4 w-4 shrink-0 text-success" />
            ) : c.ok === false ? (
              <CircleAlert className="mt-0.5 h-4 w-4 shrink-0 text-danger" />
            ) : (
              <Info className="mt-0.5 h-4 w-4 shrink-0 text-warning" />
            )}
            <div className="min-w-0">
              <p className="text-sm font-medium text-text">{c.title}</p>
              <p className="mt-0.5 text-xs text-muted">{c.body}</p>
            </div>
          </li>
        ))}
        {/* dmarc comes from the live BIMI lookup: null = not checked (domain not
            verified yet), so the row stays a hedged suggestion. */}
        {!dmarc?.record && (
          <li className="flex items-start gap-2.5 rounded-lg border border-border bg-bg px-3 py-2.5">
            <Info className="mt-0.5 h-4 w-4 shrink-0 text-warning" />
            <div className="min-w-0 flex-1">
              <p className="text-sm font-medium text-text">
                {dmarc ? 'No DMARC record found' : 'Publish a DMARC record'}
              </p>
              <p className="mt-0.5 text-xs text-muted">
                Gmail and Yahoo expect one from bulk senders. Add this TXT record
                {dmarc ? ':' : ' if you have not already:'}
              </p>
              <div className="mt-2 space-y-1 text-xs">
                <CopyableMono value={`_dmarc.${domain.domain}`} truncate />
                <CopyableMono value="v=DMARC1; p=none;" truncate />
              </div>
            </div>
          </li>
        )}
      </ul>

      <h3 className="mt-6 text-sm font-semibold text-text">Tips</h3>
      <ol className="mt-2 space-y-3">
        {TIPS.map((t, i) => (
          <li key={t.title} className="flex gap-3">
            <span className="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-surface-2 text-[11px] font-medium text-muted">
              {i + 1}
            </span>
            <div className="min-w-0">
              <p className="text-sm font-medium text-text">{t.title}</p>
              <p className="mt-0.5 text-xs text-muted">{t.body}</p>
            </div>
          </li>
        ))}
      </ol>

      <div className="mt-6 rounded-lg bg-surface-2 px-3 py-2.5 text-xs text-muted">
        <span className="font-medium text-text">Check a real message:</span> in Gmail open the email, then ⋮ →
        Show original. SPF, DKIM and DMARC should all say PASS. A free scorer like{' '}
        <a href="https://www.mail-tester.com" target="_blank" rel="noreferrer" className="text-accent hover:underline">
          mail-tester.com
        </a>{' '}
        lists anything else that counts against you.
      </div>

      <div className="mt-5 flex justify-end">
        <Button variant="outline" onClick={onClose}>
          Close
        </Button>
      </div>
    </Modal>
  )
}
