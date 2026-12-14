import { useEffect, useRef, useState } from 'react'
import FastLaneCard from '../components/FastLaneCard'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom'
import { dash } from '../lib/paths'
import { useAuth } from '../auth/AuthContext'
import { ArrowLeft, CircleCheck, CircleX, ExternalLink, MailWarning, RefreshCw, ShieldAlert, Trash2, X, Zap } from 'lucide-react'
import api from '../lib/api'
import { Button, Card, Field, Input, Modal, PageHeader, Spinner } from '../components/ui'
import SkeletonGroup, { Skeleton, SkeletonPageHeader, SkeletonTable } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import LoadError from '../components/LoadError'
import StatusPill from '../components/StatusPill'
import RecordSection from '../components/RecordSection'
import InboundCard from '../components/InboundCard'
import Toggle from '../components/Toggle'
import SenderLogoCard from '../components/SenderLogoCard'
import SpamTipsModal from '../components/SpamTipsModal'
import BrandBadge, { BrandCard } from '../components/BrandBadge'
import { autoDeleteInfo, autoDeleteLabel, mailFromPill, overallDomainPill } from '../lib/domainStatus'
import { BRAND_LOGOS } from '../components/BrandLogos'
import { clearDcApplied, isDcApplied, markDcApplied } from '../lib/domainConnectState'
import { formatDate, formatDateTime, formatTime } from '../lib/dates'
import { SUPPORT_EMAIL } from '../lib/snippets'

// Domain Connect providerIds are domains ("cloudflare.com") - map the ones we
// have marks for. Unknown providers render as text only.
function providerLogo(dc) {
  if (dc?.provider_id?.startsWith('cloudflare')) return BRAND_LOGOS.cloudflare
  return null
}

export default function DomainDetail() {
  const { user, account, can } = useAuth()
  const { id } = useParams()
  const navigate = useNavigate()
  const [domain, setDomain] = useState(null)
  const [trackingBusy, setTrackingBusy] = useState(false)
  const [trackingError, setTrackingError] = useState('')
  const [checking, setChecking] = useState(false)
  const [spamTips, setSpamTips] = useState(false)
  // DMARC lookup result from the BIMI check (SenderLogoCard); null = not checked.
  const [dmarc, setDmarc] = useState(null)
  const [confirmOpen, setConfirmOpen] = useState(false)
  const [confirmText, setConfirmText] = useState('')
  const [deleting, setDeleting] = useState(false)
  const [error, setError] = useState(null)
  const [dc, setDc] = useState(null)
  const dcFetched = useRef(false)
  // Set when the customer came back from a successful Domain Connect apply
  // (kept across reloads for a day) - drives the "Verifying" progress card.
  const [dcApplied, setDcApplied] = useState(() => isDcApplied(id))
  const [dcError, setDcError] = useState(false)
  const [lastChecked, setLastChecked] = useState(null)
  const [loadError, setLoadError] = useState(null)
  // The first check after a release reconnects the domain (and clears
  // released_at), so remember for this visit that its DNS records changed.
  const [wasReleased, setWasReleased] = useState(false)
  const [searchParams, setSearchParams] = useSearchParams()
  const poll = useRef(null)
  const gate = useSkeletonGate(!!domain)

  function load() {
    setLoadError(null)
    return api
      .get(`/domains/${id}`)
      .then((r) => {
        setDomain(r.data.data)
        if (r.data.data?.released_at) setWasReleased(true)
        setLastChecked(new Date())
      })
      .catch(setLoadError)
  }

  async function verify() {
    setChecking(true)
    try {
      const { data } = await api.post(`/domains/${id}/verify`)
      setDomain(data.data)
      setLastChecked(new Date())
    } catch (err) {
      // Another account verified this domain first: show the "in use" state
      // (which also stops the poll). Other failures are transient - the next
      // check retries, and the page keeps the last known state.
      if (err.response?.data?.error === 'domain_claimed') {
        setDomain((d) => (d ? { ...d, claimed: true } : d))
        setLastChecked(new Date())
      }
    } finally {
      setChecking(false)
    }
  }

  // Optimistic toggle with revert - the PATCH only accepts these two fields.
  async function setTracking(field, value) {
    const before = domain
    setTrackingError('')
    setTrackingBusy(true)
    setDomain({ ...domain, [field]: value })
    try {
      const { data } = await api.patch(`/domains/${id}`, { [field]: value })
      setDomain(data.data)
    } catch (err) {
      setDomain(before)
      setTrackingError(err.response?.data?.message || 'Could not update tracking.')
    } finally {
      setTrackingBusy(false)
    }
  }

  async function remove() {
    setDeleting(true)
    setError(null)
    try {
      await api.delete(`/domains/${id}`)
      // Re-adding the same name RESTORES this row (same id), so a leftover
      // "records added" marker would show the progress card for records that
      // no longer exist.
      clearDcApplied(id)
      navigate(dash(account, '/domains'))
    } catch (err) {
      setError(err.response?.data?.message || 'Could not delete this domain.')
      setDeleting(false)
    }
  }

  useEffect(() => {
    load()
  }, [id])

  // Landing back from a Domain Connect authorize (?dc=done): the provider
  // just wrote our records, so remember that, check immediately instead of
  // waiting for the 15s poll, and drop the marker from the URL. Per the spec
  // a cancel/decline comes back to the same URL with ?error=, and must not
  // read as a success.
  useEffect(() => {
    if (searchParams.get('dc') === 'done') {
      setSearchParams({}, { replace: true })
      if (searchParams.get('error')) {
        setDcError(true)
        return
      }
      markDcApplied(id)
      setDcApplied(true)
      verify()
    }
  }, [])

  // One availability check per visit: which DNS provider hosts this domain,
  // and does it support one-click configuration? Also feeds the Provider meta
  // on verified domains (server caches discovery, so this stays cheap).
  useEffect(() => {
    if (!domain || domain.claimed || dcFetched.current) return
    dcFetched.current = true
    api.get(`/domains/${id}/domain-connect`).then((r) => setDc(r.data.data)).catch(() => {})
  }, [domain])

  // Auto-poll while pending so the pills flip on their own. MAIL FROM can
  // still be propagating after the domain itself verifies; stop on its
  // terminal "failed" (the Check status button re-initiates it).
  const mailFromSettling =
    domain?.mail_from_status === 'pending' || domain?.mail_from_status === 'temporary_failure'

  // A claimed domain cannot change on its own (the other account has to
  // remove it), so it is not polled - Check status re-asks on demand.
  useEffect(() => {
    if (domain && !domain.claimed && (domain.verification_status !== 'verified' || mailFromSettling)) {
      poll.current = setInterval(verify, 15000)
      return () => clearInterval(poll.current)
    }
  }, [domain?.verification_status, domain?.mail_from_status, domain?.claimed])

  // The progress card has done its job once setup completes, or once DKIM
  // fails (the records card + Auto configure take over again).
  const dcSettled =
    domain &&
    ((domain.verification_status === 'verified' && domain.mail_from_status === 'success') ||
      domain.verification_status === 'failed')

  useEffect(() => {
    if (dcApplied && dcSettled) {
      clearDcApplied(id)
      setDcApplied(false)
    }
  }, [dcApplied, dcSettled])

  // Only the first load can fail the page - the 15s poll goes through
  // verify(), which never touches loadError.
  if (loadError && !domain) {
    return <LoadError error={loadError} onRetry={load} backTo={dash(account, '/domains')} backLabel="Back to domains" />
  }

  if (!gate.ready) {
    return !gate.showSkeleton ? null : (
      <SkeletonGroup>
        <Skeleton className="mb-4 h-3.5 w-28" />
        <SkeletonPageHeader action />
        <div className="mb-4 flex gap-6">
          <Skeleton className="h-3.5 w-28" />
          <Skeleton className="h-3.5 w-28" />
          <Skeleton className="h-3.5 w-28" />
          <Skeleton className="h-3.5 w-28" />
        </div>
        <SkeletonTable cols={4} rows={5} />
      </SkeletonGroup>
    )
  }

  const claimed = !!domain.claimed
  // Cloud brand verification: mail using the brand is held from this domain.
  const brandHeld = !!domain.brand && domain.brand.state !== 'authorized'
  const verified = domain.verification_status === 'verified'
  // The domain reads Verified only when every required section is done -
  // sending is gated on DKIM alone, which "Sending: Enabled" keeps truthful.
  const setupComplete = verified && domain.mail_from_status === 'success'
  const overallPill = overallDomainPill(domain)
  const brandingPill = mailFromPill(domain)
  const autoDelete = autoDeleteInfo(domain)
  const showProgress = dcApplied && !dcSettled
  const providerName = dc?.provider_name || 'your DNS provider'
  const trackingHost = domain.tracking_subdomain ? `${domain.tracking_subdomain}.${domain.domain}` : null

  return (
    <div>
      <Link to={dash(account, '/domains')} className="mb-4 inline-flex items-center gap-1.5 text-sm text-muted hover:text-text">
        <ArrowLeft className="h-4 w-4" /> Domains
      </Link>

      <PageHeader
        title={domain.domain}
        action={
          <div className="flex flex-wrap gap-2">
            <Button variant="ghost" onClick={() => setSpamTips(true)}>
              <MailWarning className="h-4 w-4" /> Emails going to spam?
            </Button>
            <Button variant="outline" onClick={verify} disabled={checking}>
              <RefreshCw className={`h-4 w-4 ${checking ? 'animate-spin' : ''}`} /> Check status
            </Button>
          </div>
        }
      />

      <SpamTipsModal open={spamTips} onClose={() => setSpamTips(false)} domain={domain} dmarc={dmarc} />

      <div className="mb-6 flex flex-wrap items-center gap-x-8 gap-y-2 rounded-xl border border-border bg-surface px-5 py-4">
        <Meta label="Verification">
          <StatusPill status={overallPill} />
        </Meta>
        {!claimed && (
          <Meta label="DKIM">
            <span className="text-sm capitalize text-text">{domain.dkim_status}</span>
          </Meta>
        )}
        <Meta label="Sending">
          <span className={`text-sm ${domain.disabled ? 'text-danger' : brandHeld ? 'text-warning' : 'text-text'}`}>
            {domain.disabled ? 'Stopped' : brandHeld ? `Held (${domain.brand.brand})` : domain.sending_enabled ? 'Enabled' : 'Disabled'}
          </span>
        </Meta>
        {domain.brand && (
          <Meta label="Brand">
            <BrandBadge domain={domain} />
          </Meta>
        )}
        {autoDelete && (
          <Meta label="Auto-remove">
            <span className={`text-sm ${autoDelete.soon ? 'text-warning' : 'text-text'}`}>
              {formatDate(autoDelete.at)}{' '}
              <span className="text-xs text-muted">({autoDeleteLabel(autoDelete).toLowerCase()})</span>
            </span>
          </Meta>
        )}
        {domain.region && (
          <Meta label="Region">
            <span className="text-sm text-text">{domain.region_label}</span>
          </Meta>
        )}
        {dc?.supported && <ProviderMeta dc={dc} />}
      </div>

      {dcError && (
        <Card className="mb-6 flex items-start justify-between gap-3 bg-danger-soft/40 p-5">
          <p className="text-sm text-text">
            {dc?.provider_name || 'Your DNS provider'} didn't add the records (cancelled or declined). Try Auto
            configure again, or add them manually below.
          </p>
          <button
            type="button"
            onClick={() => setDcError(false)}
            className="shrink-0 text-muted hover:text-text"
            aria-label="Dismiss"
          >
            <X className="h-4 w-4" />
          </button>
        </Card>
      )}

      {autoDelete?.soon && (
        <Card className="mb-6 border-warning/40 bg-warning-soft/40 p-5">
          <p className="text-sm text-text">
            Unverified domains are removed automatically. Verify{' '}
            <span className="font-mono">{domain.domain}</span> by <strong>{formatDate(autoDelete.at)}</strong>{' '}
            or it will be removed from your account. You can add it again later.
          </p>
        </Card>
      )}

      {domain.disabled && <DisabledCard domain={domain} />}

      <BrandCard domain={domain} />

      {claimed && <ClaimedCard domain={domain} checking={checking} onCheck={verify} />}

      {!claimed && wasReleased && !verified && <ReleasedCard domain={domain} />}

      {!claimed && showProgress && (
        <VerifyingCard domain={domain} dc={dc} providerName={providerName} lastChecked={lastChecked} />
      )}

      {!claimed && setupComplete && (
        <Card className="bg-success-soft/40 p-5">
          <p className="text-sm text-text">
            Send from any address <span className="font-mono">@{domain.domain}</span>.
          </p>
        </Card>
      )}

      {!claimed && (
      <Card className={`p-5 ${setupComplete || showProgress ? 'mt-6' : ''}`}>
        <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
          <div className="min-w-0">
            <h3 className="text-sm font-semibold text-text">
              {setupComplete || showProgress
                ? 'DNS records'
                : !verified
                  ? 'Add these DNS records'
                  : 'Finish your sender branding'}
            </h3>
            {!setupComplete && (
              <p className="mt-1 text-sm text-muted">
                {showProgress
                  ? `Added automatically via ${providerName}. Shown for reference.`
                  : 'Add the following records at your DNS provider. We check automatically every 15 seconds.'}
              </p>
            )}
          </div>
          {dc?.supported && !setupComplete && !showProgress && (
            <AutoConfigureButton dc={dc} />
          )}
        </div>

        <div className="space-y-5">
          {domain.ownership?.required && (
            <div>
              <p className="mb-3 rounded-lg bg-surface-2 px-3 py-2 text-xs text-muted">
                Another account has also added this domain. To prove it is yours, add this TXT record too -
                the domain verifies only for the account whose record is in your DNS.
              </p>
              <RecordSection title="Ownership" status="pending" records={[domain.ownership.record]} />
            </div>
          )}
          <RecordSection
            title="Domain verification"
            status={domain.verification_status}
            records={domain.dns_records.filter((r) => r.type === 'CNAME' && r.name !== trackingHost)}
          />
          <RecordSection
            title="Sender branding"
            status={brandingPill}
            records={domain.dns_records.filter((r) => r.type !== 'CNAME')}
          />
          {trackingHost && (
            <RecordSection
              title="Click tracking"
              status={domain.tracking_status || 'pending'}
              records={domain.dns_records.filter((r) => r.name === trackingHost)}
            />
          )}
          <RecordSection
            title="DMARC"
            note="optional"
            records={[{ type: 'TXT', name: `_dmarc.${domain.domain}`, value: 'v=DMARC1; p=none;' }]}
          />
        </div>

        {(!verified || mailFromSettling) && !showProgress && (
          <div className="mt-4 flex items-center gap-2 text-xs text-muted">
            <Spinner className="h-3.5 w-3.5" />
            Waiting for DNS to propagate…
          </div>
        )}
      </Card>
      )}

      {!claimed && (
      <Card className="mt-6 p-5">
        <h3 className="text-sm font-semibold text-text">Open and click tracking</h3>
        <p className="mt-1 text-sm text-muted">
          Off by default. Opens add a transparent pixel to HTML mail; clicks rewrite links through a tracking
          redirect. Both show on the Email Logs timeline and fire the{' '}
          <span className="font-mono text-xs">email.opened</span> / <span className="font-mono text-xs">email.clicked</span>{' '}
          webhooks. Add <span className="font-mono text-xs">data-no-track</span> to a link (API and broadcasts) to leave it untouched.
        </p>
        <div className="mt-4 space-y-3">
          {[
            ['track_opens', 'Track opens'],
            ['track_clicks', 'Track clicks'],
          ].map(([field, label]) => (
            <div key={field} className="flex items-center justify-between gap-3">
              <span className="text-sm text-text">{label}</span>
              <Toggle
                checked={!!domain[field]}
                disabled={!can('domains.write') || trackingBusy}
                onChange={(v) => setTracking(field, v)}
              />
            </div>
          ))}
        </div>
        {trackingError && <p className="mt-3 text-sm text-danger">{trackingError}</p>}
      </Card>
      )}

      {domain.inbound && (
        <InboundCard
          domain={domain}
          onChange={setDomain}
          canWrite={can('domains.write')}
          canReadWebhooks={can('webhooks.read')}
          account={account}
        />
      )}

      {verified && <SenderLogoCard domain={domain} canWrite={can('domains.write')} onDmarc={setDmarc} />}

      {verified && !claimed && <FastLaneCard domain={domain} canWrite={can('domains.write')} />}

      <Card className="mt-6 border-danger/40 bg-danger-soft/40 p-5">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <h3 className="text-sm font-semibold text-text">Delete domain</h3>
            <p className="mt-1 text-sm text-muted">
              {claimed
                ? "Removes this domain from your account. The account that verified it isn't affected."
                : "Removes this domain and its sending setup. You'll need to re-add and re-verify DNS to send from it again."}
            </p>
          </div>
          <Button variant="danger" className="shrink-0" onClick={() => setConfirmOpen(true)}>
            <Trash2 className="h-4 w-4" /> Delete
          </Button>
        </div>
      </Card>

      <Modal
        open={confirmOpen}
        onClose={() => {
          if (deleting) return
          setConfirmOpen(false)
          setConfirmText('')
          setError(null)
        }}
        title="Delete this domain?"
      >
        <p className="mb-4 text-sm text-muted">
          This removes <span className="font-mono text-text">{domain.domain}</span> and its
          sending setup. Sending stops immediately. To confirm, type the domain name below.
        </p>

        {error && (
          <div className="mb-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>
        )}

        <Field hint={`Type ${domain.domain} to confirm`}>
          <Input
            value={confirmText}
            onChange={(e) => setConfirmText(e.target.value)}
            placeholder={domain.domain}
            autoFocus
          />
        </Field>

        <div className="mt-5 flex justify-end gap-2">
          <Button
            variant="outline"
            onClick={() => {
              setConfirmOpen(false)
              setConfirmText('')
              setError(null)
            }}
            disabled={deleting}
          >
            Cancel
          </Button>
          <Button
            variant="danger"
            onClick={remove}
            disabled={deleting || confirmText.trim() !== domain.domain}
          >
            {deleting ? 'Deleting…' : 'Delete domain'}
          </Button>
        </div>
      </Modal>
    </div>
  )
}

// One domain, one account: another Sendscape account verified this domain
// first. Its DNS records would be the owner's and can never verify here, so
// this card replaces them and says exactly what to do instead.
function ClaimedCard({ domain, checking, onCheck }) {
  return (
    <Card className="border-danger/40 bg-danger-soft/40 p-5">
      <div className="flex items-start gap-3">
        <ShieldAlert className="mt-0.5 h-5 w-5 shrink-0 text-danger" />
        <div className="min-w-0">
          <h3 className="text-sm font-semibold text-text">This domain is already in use</h3>
          <p className="mt-1 text-sm text-muted">
            <span className="font-mono text-text">{domain.domain}</span> is verified on another Sendscape
            account. A domain can only send from one account at a time, so it can't be verified here.
          </p>
          <ul className="mt-3 list-disc space-y-1 pl-5 text-sm text-muted">
            <li>
              If the other account is yours, delete the domain there, then click Check status. You'll get new
              DNS records to add.
            </li>
            <li>
              Don't recognise the other account? Contact{' '}
              <a href={`mailto:${SUPPORT_EMAIL}`} className="text-accent hover:underline">
                {`${SUPPORT_EMAIL}`}
              </a>
              .
            </li>
          </ul>
          <Button size="sm" variant="outline" className="mt-4" onClick={onCheck} disabled={checking}>
            <RefreshCw className={`h-4 w-4 ${checking ? 'animate-spin' : ''}`} /> Check status
          </Button>
        </div>
      </div>
    </Card>
  )
}

// Stopped on this domain's own bounce or complaint rate (Mailgun's model);
// only Sendscape support re-enables it.
function DisabledCard({ domain }) {
  return (
    <Card className="mb-6 border-danger/40 bg-danger-soft/40 p-5">
      <h3 className="text-sm font-semibold text-danger">Sending from this domain is stopped</h3>
      <p className="mt-1 text-sm text-text">{domain.disabled.reason}</p>
      <p className="mt-1 text-sm text-muted">
        Stopped on {formatDateTime(domain.disabled.disabled_at)}. Your other domains keep sending. Remove the
        addresses that bounced or complained (Suppressions), find where the list came from, then contact support to
        re-enable <span className="font-mono text-text">{domain.domain}</span>.
      </p>
    </Card>
  )
}

function ReleasedCard({ domain }) {
  return (
    <Card className="mb-6 border-warning/40 bg-warning-soft/40 p-5">
      <h3 className="text-sm font-semibold text-text">Update your DKIM records</h3>
      <p className="mt-1 text-sm text-muted">
        <span className="font-mono text-text">{domain.domain}</span> was disconnected from our sending
        infrastructure while this account was suspended. Reconnecting it creates new DKIM keys, so the three
        DKIM CNAME records below have changed: replace the old ones in your DNS. Your other settings are
        unchanged.
      </p>
    </Card>
  )
}

function Meta({ label, children }) {
  return (
    <div>
      <div className="mb-1 text-xs text-muted">{label}</div>
      {children}
    </div>
  )
}

// Resend-style provider meta: logo + name, linking to the provider's DNS
// control panel when Domain Connect discovery exposes one.
function ProviderMeta({ dc }) {
  const Logo = providerLogo(dc)
  const inner = (
    <>
      {Logo && <Logo className="h-4 w-4 shrink-0" />}
      {/* self-baseline: without it the logo sets the row's baseline and lifts the name above the other meta values. */}
      <span className="self-baseline text-sm text-text">{dc.provider_name}</span>
    </>
  )

  return (
    <Meta label="Provider">
      {dc.url_control_panel ? (
        <a
          href={dc.url_control_panel}
          target="_blank"
          rel="noopener"
          className="inline-flex items-center gap-1.5 hover:opacity-80"
        >
          {inner}
          <ExternalLink className="h-3 w-3 text-muted" />
        </a>
      ) : (
        <span className="inline-flex items-center gap-1.5">{inner}</span>
      )}
    </Meta>
  )
}

function AutoConfigureButton({ dc }) {
  const Logo = providerLogo(dc)

  return (
    <Button
      size="sm"
      variant="outline"
      className="shrink-0"
      // Same tab: the provider redirects back here with ?dc=done, so a new
      // tab would leave the customer with two copies of this page.
      onClick={() => window.location.assign(dc.url)}
    >
      {Logo ? <Logo className="h-4 w-4" /> : <Zap className="h-4 w-4" />} Auto configure
    </Button>
  )
}

// Shown after a successful Domain Connect apply until setup completes, so the
// customer can see the records are in and we're confirming them - rather than
// a page that looks exactly like it did before they clicked.
function VerifyingCard({ domain, dc, providerName, lastChecked }) {
  const Logo = providerLogo(dc)
  const dkim = domain.verification_status === 'verified' ? 'done' : 'waiting'
  const branding =
    domain.mail_from_status === 'success' ? 'done' : domain.mail_from_status === 'failed' ? 'failed' : 'waiting'

  return (
    <Card className="bg-accent-soft/40 p-5">
      <div className="flex items-start gap-3">
        {Logo ? <Logo className="mt-0.5 h-5 w-5 shrink-0" /> : <Zap className="mt-0.5 h-5 w-5 shrink-0 text-accent" />}
        <div className="min-w-0">
          <h3 className="text-sm font-semibold text-text">
            {dc?.provider_name ? `${dc.provider_name} added your DNS records` : 'Your DNS records were added'}
          </h3>
          <p className="mt-1 text-sm text-muted">
            We're now confirming them. This usually takes a few minutes.
          </p>
        </div>
      </div>

      <ul className="mt-4 space-y-2.5">
        <Step state="done">Records added at {providerName}</Step>
        <Step state={dkim}>Domain verification (DKIM)</Step>
        <Step state={branding}>
          Sender branding
          {branding === 'failed' && <span className="text-muted"> - use Check status to retry</span>}
        </Step>
      </ul>

      {lastChecked && <p className="mt-4 text-xs text-muted">Last checked {formatTime(lastChecked)}</p>}
    </Card>
  )
}

function Step({ state, children }) {
  return (
    <li className="flex items-center gap-2.5 text-sm text-text">
      {state === 'done' ? (
        <CircleCheck className="h-4 w-4 shrink-0 text-success" />
      ) : state === 'failed' ? (
        <CircleX className="h-4 w-4 shrink-0 text-danger" />
      ) : (
        <Spinner className="h-4 w-4 shrink-0" />
      )}
      <span className="min-w-0">{children}</span>
    </li>
  )
}
