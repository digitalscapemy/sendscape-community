import { useEffect, useRef, useState } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import { dash } from '../lib/paths'
import { useAuth } from '../auth/AuthContext'
import { ArrowLeft, Eye, FlaskConical, Users, XCircle } from 'lucide-react'
import api from '../lib/api'
import { Button, Card, EmptyState, PageHeader, Spinner } from '../components/ui'
import SkeletonGroup, { SkeletonPageHeader, SkeletonTable } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import { formatDate, formatDateTimeShort } from '../lib/dates'
import StatusPill from '../components/StatusPill'
import BroadcastCompose from './BroadcastCompose'
import { BROADCAST_PILL } from './Broadcasts'
import { PreviewModal, TestSendModal } from '../components/BroadcastModals'
import LoadError from '../components/LoadError'
import usePerPage from '../lib/usePerPage'
import Pager from '../components/Pager'
import TableCard, { STICKY_HEAD, ViewportPage } from '../components/TableCard'

// Merged recipient statuses: delivery lifecycle (send log) + fan-out outcomes.
const RECIPIENT_FILTERS = ['all', 'delivered', 'accepted', 'bounced', 'complained', 'failed', 'skipped', 'pending']
const RECIPIENT_PILL = {
  pending: { status: 'pending', label: 'Pending' },
  skipped: { status: 'disabled', label: 'Skipped' },
}

/**
 * Route target for the dashboard's /broadcasts/:id - renders the compose screen while
 * the broadcast is a draft, the results screen after it leaves the nest.
 */
export default function BroadcastDetail() {
  const { user, account } = useAuth()
  const { id } = useParams()
  const [broadcast, setBroadcast] = useState(null)
  const [loadError, setLoadError] = useState(null)
  const gate = useSkeletonGate(!!broadcast)

  // Also the poll target of both views below. A failed poll only records the
  // error; the page keeps showing the broadcast it already has.
  function load() {
    setLoadError(null)
    return api
      .get(`/broadcasts/${id}`)
      .then((r) => setBroadcast(r.data.data))
      .catch(setLoadError)
  }

  useEffect(() => {
    setBroadcast(null)
    load()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id])

  if (loadError && !broadcast) {
    return (
      <LoadError
        error={loadError}
        onRetry={load}
        backTo={dash(account, '/broadcasts')}
        backLabel="All broadcasts"
      />
    )
  }

  if (!gate.ready) {
    return !gate.showSkeleton ? null : (
      <SkeletonGroup>
        <SkeletonPageHeader action />
        <SkeletonTable cols={3} rows={6} />
      </SkeletonGroup>
    )
  }

  if (broadcast.status === 'draft') {
    return <BroadcastCompose broadcast={broadcast} onChanged={load} />
  }

  if (broadcast.status === 'scheduled') {
    return <ScheduledView broadcast={broadcast} reload={load} />
  }

  return <BroadcastResults broadcast={broadcast} reload={load} />
}

// Read-only while the clock runs: the content is frozen (edit = cancel first),
// but preview and test send still work, and cancelling returns the draft.
function ScheduledView({ broadcast, reload }) {
  const { user, account } = useAuth()
  const navigate = useNavigate()
  const [modal, setModal] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  // Poll while the clock runs, so the page moves on to the results view on
  // its own when the dispatcher fires it (the parent re-renders by status).
  // Through a ref: `reload` is a new function every parent render, and as an
  // effect dependency it would restart the interval each time.
  const reloadRef = useRef(reload)
  reloadRef.current = reload
  useEffect(() => {
    const t = setInterval(() => reloadRef.current(), 15000)
    return () => clearInterval(t)
  }, [broadcast.id])

  async function cancel() {
    if (!confirm('Cancel the schedule? The broadcast goes back to being a draft you can edit and send later.')) return
    setBusy(true)
    setError('')
    try {
      await api.post(`/broadcasts/${broadcast.id}/cancel`)
      await reload()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not cancel the schedule.')
    } finally {
      setBusy(false)
    }
  }

  const count = broadcast.audience_count

  return (
    <div>
      <button
        onClick={() => navigate(dash(account, '/broadcasts'))}
        className="mb-4 flex items-center gap-1 text-sm text-muted hover:text-text"
      >
        <ArrowLeft className="h-4 w-4" /> All broadcasts
      </button>

      <PageHeader
        title={broadcast.subject || '(no subject)'}
        description={`From ${broadcast.from_name ? `${broadcast.from_name} <${broadcast.from_address}>` : broadcast.from_address}`}
        action={<StatusPill {...BROADCAST_PILL.scheduled} />}
      />

      {error && <div className="mb-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}

      <Card className="space-y-5 px-5 py-5">
        <div className="min-w-0">
          <div className="text-sm font-medium text-text">Scheduled for {formatDateTimeShort(broadcast.scheduled_at)}</div>
          <div className="mt-0.5 text-xs text-muted">
            {count === null || count === undefined
              ? 'The audience is counted when it fires.'
              : `Will send to ${count} contact${count === 1 ? '' : 's'} as of now - new contacts and unsubscribes are picked up when it fires.`}
            {user?.timezone ? ` Times shown in ${user.timezone.replace(/_/g, ' ')}.` : ''}
          </div>
        </div>

        <div className="flex flex-wrap gap-2">
          <Button variant="outline" onClick={() => setModal('preview')}>
            <Eye className="h-4 w-4" /> Preview
          </Button>
          <Button variant="outline" onClick={() => setModal('test')}>
            <FlaskConical className="h-4 w-4" /> Send test
          </Button>
          <Button variant="secondary" onClick={cancel} disabled={busy} className="sm:ml-auto">
            <XCircle className="h-4 w-4" /> {busy ? 'Cancelling…' : 'Cancel schedule'}
          </Button>
        </div>
        <p className="text-xs text-muted">To change the content or the audience, cancel the schedule first - it becomes an editable draft again.</p>
      </Card>

      <PreviewModal broadcastId={broadcast.id} open={modal === 'preview'} onClose={() => setModal(null)} />
      <TestSendModal broadcastId={broadcast.id} open={modal === 'test'} onClose={() => setModal(null)} />
    </div>
  )
}

// Staged sending (backend StagedSending): big broadcasts go out in waves
// and wait for each wave's bounces. Paused = the list looked dirty; the
// customer resumes (waves restart from 50) or stops the rest.
function StagingNotice({ broadcast, onChanged }) {
  const s = broadcast.staging
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  async function act(action) {
    setBusy(true)
    setError('')
    try {
      await api.post(`/broadcasts/${broadcast.id}/${action}`)
      onChanged()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not do that. Try again.')
    } finally {
      setBusy(false)
    }
  }

  if (broadcast.status === 'paused') {
    return (
      <div className="mb-4 rounded-lg border border-danger/40 bg-danger-soft/40 px-4 py-3 text-sm">
        <div className="font-medium text-danger">Sending paused after wave {s.wave}</div>
        <p className="mt-1 text-text">
          The first recipients bounced or complained more than a healthy list does, so the rest was held back to
          protect your sending reputation. The addresses that bounced are already on your suppression list.
        </p>
        <p className="mt-1 text-muted">
          {s.can_resume
            ? 'Check where this list came from. Resume sends the rest in waves again, starting with 50.'
            : 'This broadcast was already resumed and paused again. Contact support to send the rest, or stop it.'}
        </p>
        {error && <p className="mt-1 text-danger">{error}</p>}
        <div className="mt-3 flex flex-wrap gap-2">
          {s.can_resume && (
            <Button size="sm" onClick={() => act('resume')} disabled={busy}>
              Resume sending
            </Button>
          )}
          <Button size="sm" variant="outline" onClick={() => act('stop')} disabled={busy}>
            Stop the rest
          </Button>
        </div>
      </div>
    )
  }

  return (
    <div className="mb-4 flex items-start gap-2 rounded-lg bg-surface-2 px-3 py-2 text-sm text-muted">
      {s.waiting && <Spinner className="mt-0.5 h-4 w-4 shrink-0" />}
      <span>
        {s.wave < s.waves
          ? `Sending in waves to protect deliverability: wave ${s.wave} of ${s.waves}.`
          : 'Sending the rest of the list.'}{' '}
        {s.waiting && 'Waiting a few minutes for the results of the last wave before sending more.'}
      </span>
    </div>
  )
}

function BroadcastResults({ broadcast, reload }) {
  const { user, account } = useAuth()
  const navigate = useNavigate()
  const [filter, setFilter] = useState('all')
  const [page, setPage] = useState(null)
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('broadcastRecipients', 50)
  const [recipientsError, setRecipientsError] = useState(null)
  const latest = useRef(0)

  function loadRecipients() {
    const params = { page: pageNum, per_page: perPage }
    if (filter !== 'all') params.status = filter
    // Only the newest request may land: a slow poll response must not
    // overwrite the page the user just switched to.
    const ticket = ++latest.current
    setRecipientsError(null)
    api
      .get(`/broadcasts/${broadcast.id}/recipients`, { params })
      .then((r) => ticket === latest.current && setPage(r.data))
      .catch((err) => ticket === latest.current && setRecipientsError(err))
  }

  useEffect(loadRecipients, [broadcast.id, broadcast.status, filter, pageNum, perPage])

  // Live progress while the fan-out runs: counters AND the recipient rows on
  // one tick. Refs keep the interval steady across re-renders.
  const tick = useRef(null)
  tick.current = () => {
    reload()
    loadRecipients()
  }
  useEffect(() => {
    if (broadcast.status !== 'sending') return
    const t = setInterval(() => tick.current(), 5000)
    return () => clearInterval(t)
  }, [broadcast.status])

  const delivered = broadcast.sent_count
  const stats = [
    { label: 'Recipients', value: broadcast.total_recipients },
    { label: 'Sent', value: delivered },
    { label: 'Failed', value: broadcast.failed_count },
    { label: 'Skipped', value: broadcast.skipped_count },
  ]

  return (
    // On md+ the stats and filters stay put and only the recipient rows
    // scroll; the strip above is one compact row, so the list keeps most of
    // the height.
    <ViewportPage>
      <button
        onClick={() => navigate(dash(account, '/broadcasts'))}
        className="mb-4 flex items-center gap-1 text-sm text-muted hover:text-text"
      >
        <ArrowLeft className="h-4 w-4" /> All broadcasts
      </button>

      <PageHeader
        title={broadcast.subject || '(no subject)'}
        description={
          broadcast.sent_at
            ? `Sent ${formatDate(broadcast.sent_at)} from ${broadcast.from_address}`
            : `From ${broadcast.from_address}`
        }
        action={<StatusPill {...(BROADCAST_PILL[broadcast.status] || { status: broadcast.status })} />}
      />

      {broadcast.error && (
        <div className="mb-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{broadcast.error}</div>
      )}

      {broadcast.staging && <StagingNotice broadcast={broadcast} onChanged={reload} />}

      {broadcast.status === 'sending' && broadcast.total_recipients === 0 && (
        <div className="mb-4 flex items-center gap-2 rounded-lg bg-surface-2 px-3 py-2 text-sm text-muted">
          <Spinner className="h-4 w-4" /> Preparing your audience - recipient counts will appear in a moment.
        </div>
      )}

      <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
        {stats.map((s) => (
          <Card key={s.label} className="px-4 py-3">
            <div className="text-xs text-muted">{s.label}</div>
            <div className="mt-0.5 text-xl font-semibold text-text">{s.value}</div>
          </Card>
        ))}
      </div>

      <div className="mb-3 flex flex-wrap gap-1.5">
        {RECIPIENT_FILTERS.map((f) => (
          <button
            key={f}
            onClick={() => { setFilter(f); setPageNum(1) }}
            className={`h-8 rounded-lg px-3 text-sm capitalize transition-colors ${
              filter === f ? 'bg-accent-soft text-accent font-medium' : 'text-muted hover:bg-surface'
            }`}
          >
            {f}
          </button>
        ))}
      </div>

      {recipientsError && !page ? (
        <LoadError error={recipientsError} onRetry={loadRecipients} title="Could not load recipients" />
      ) : !page ? (
        <SkeletonGroup>
          <SkeletonTable cols={3} rows={5} />
        </SkeletonGroup>
      ) : page.data.length === 0 ? (
        <EmptyState icon={Users} title="No recipients" description="No recipients match this filter." />
      ) : (
        <>
          <TableCard>
            <table className="w-full text-sm">
              <thead className={STICKY_HEAD}>
                <tr className="border-b border-border text-left text-xs text-muted">
                  <th className="px-5 py-2.5 font-medium">Recipient</th>
                  <th className="px-5 py-2.5 font-medium">Status</th>
                  <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Detail</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {page.data.map((r) => (
                  <tr key={r.id}>
                    <td className="px-5 py-3 font-mono text-xs text-text">{r.email}</td>
                    <td className="px-5 py-3">
                      <StatusPill {...(RECIPIENT_PILL[r.status] || { status: r.status })} />
                    </td>
                    <td className="hidden px-5 py-3 text-xs text-muted sm:table-cell">{r.error || '-'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </TableCard>

          <Pager
            page={page}
            perPage={perPage}
            onPerPage={(v) => { setPerPage(v); setPageNum(1) }}
            onPage={setPageNum}
            noun={['recipient', 'recipients']}
          />
        </>
      )}
    </ViewportPage>
  )
}
