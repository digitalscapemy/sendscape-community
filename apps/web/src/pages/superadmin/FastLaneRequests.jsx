import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { Zap } from 'lucide-react'
import api from '../../lib/api'
import { Button, EmptyState, PageHeader } from '../../components/ui'
import SkeletonGroup, { SkeletonTable } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import usePerPage from '../../lib/usePerPage'
import Pager from '../../components/Pager'
import TableCard, { STICKY_HEAD, ViewportPage } from '../../components/TableCard'
import LoadError from '../../components/LoadError'
import StatusPill from '../../components/StatusPill'
import SlideOver from '../../components/SlideOver'
import { formatDate, formatDateTime } from '../../lib/dates'

// Customers' per-domain fast lane requests (backend App\Services\FastLane).
// Approving switches fast lane on for that one domain and mails the customer;
// rejecting needs a reason, which is mailed to them as written.
const PILL = {
  pending: { status: 'pending', label: 'Pending' },
  approved: { status: 'enabled', label: 'Approved' },
  rejected: { status: 'declined', label: 'Rejected' },
  revoked: { status: 'paused', label: 'Revoked' },
  withdrawn: { status: 'disabled', label: 'Withdrawn' },
}

const USE_CASE = {
  transactional: 'Transactional',
  notifications: 'Notifications',
  marketing: 'Marketing / newsletters',
  other: 'Other',
}

const textarea =
  'w-full rounded-lg border border-border bg-bg px-3 py-2 text-sm text-text placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-accent/40'

export default function SuperadminFastLaneRequests() {
  const [page, setPage] = useState(null)
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('superadminFastLane', 25)
  const [status, setStatus] = useState('pending')
  const [selected, setSelected] = useState(null)
  const [loadError, setLoadError] = useState(null)
  const gate = useSkeletonGate(!!page)

  const load = useCallback(() => {
    setLoadError(null)
    return api
      .get('/superadmin/fast-lane-requests', { params: { page: pageNum, per_page: perPage, status } })
      .then((r) => setPage(r.data))
      .catch((err) => setLoadError(err))
  }, [pageNum, perPage, status])

  useEffect(() => {
    load()
  }, [load])

  return (
    <ViewportPage>
      <PageHeader
        title="Fast lane"
        description="Requests from paid customers to send a domain's email without throttling. Check the evidence before approving."
      />

      <div className="mb-4 flex flex-wrap gap-2">
        {['pending', 'approved', 'rejected', 'revoked', 'all'].map((s) => (
          <button
            key={s}
            type="button"
            onClick={() => {
              setStatus(s)
              setPageNum(1)
            }}
            className={`rounded-full px-3 py-1 text-xs font-medium capitalize ${
              status === s ? 'bg-accent-soft text-accent' : 'bg-surface-2 text-muted hover:text-text'
            }`}
          >
            {s}
            {s === 'pending' && page?.counts?.pending != null ? ` · ${page.counts.pending}` : ''}
          </button>
        ))}
      </div>

      {loadError && !page ? (
        <LoadError error={loadError} onRetry={load} />
      ) : !gate.ready ? (
        gate.showSkeleton && (
          <SkeletonGroup>
            <SkeletonTable cols={5} rows={6} />
          </SkeletonGroup>
        )
      ) : page.data.length === 0 ? (
        <EmptyState icon={Zap} title="No requests" description="Nothing in this list." />
      ) : (
        <>
          <TableCard>
            <table className="w-full text-sm">
              <thead className={STICKY_HEAD}>
                <tr className="border-b border-border text-left text-xs text-muted">
                  <th className="px-5 py-2.5 font-medium">Domain</th>
                  <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Account</th>
                  <th className="hidden px-5 py-2.5 font-medium md:table-cell">Use</th>
                  <th className="px-5 py-2.5 font-medium">Status</th>
                  <th className="hidden px-5 py-2.5 font-medium lg:table-cell">Requested</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {page.data.map((r) => (
                  <tr key={r.id} onClick={() => setSelected(r)} className="cursor-pointer hover:bg-surface-2">
                    <td className="px-5 py-3 font-mono text-xs text-text">{r.domain}</td>
                    <td className="hidden max-w-[14rem] truncate px-5 py-3 text-muted sm:table-cell">{r.user?.email}</td>
                    <td className="hidden px-5 py-3 text-muted md:table-cell">
                      {USE_CASE[r.use_case]} · {r.daily_volume.toLocaleString()}/day
                    </td>
                    <td className="px-5 py-3">
                      <StatusPill {...(PILL[r.status] || { status: r.status })} />
                    </td>
                    <td className="hidden px-5 py-3 text-xs text-muted lg:table-cell">{formatDateTime(r.created_at)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </TableCard>

          <Pager
            page={page}
            perPage={perPage}
            onPerPage={(v) => {
              setPerPage(v)
              setPageNum(1)
            }}
            onPage={setPageNum}
            noun={['request', 'requests']}
          />
        </>
      )}

      <RequestSlideOver
        request={selected}
        onClose={() => setSelected(null)}
        onDecided={() => {
          setSelected(null)
          load()
        }}
      />
    </ViewportPage>
  )
}

function RequestSlideOver({ request, onClose, onDecided }) {
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    setNote('')
    setError('')
  }, [request?.id])

  async function decide(action) {
    setError('')
    setBusy(true)
    try {
      await api.post(`/superadmin/fast-lane-requests/${request.id}/${action}`, { note: note || null })
      onDecided()
    } catch (err) {
      setError(err.response?.data?.message || 'That did not work.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <SlideOver open={!!request} onClose={onClose} title={request ? `Fast lane: ${request.domain}` : ''}>
      {request && (
        <div className="space-y-5 text-sm">
          <div className="flex items-center justify-between gap-2">
            <StatusPill {...(PILL[request.status] || { status: request.status })} />
            {request.user && (
              <Link to={`/superadmin/users/${request.user.id}`} className="text-xs text-accent hover:underline">
                {request.user.email}
              </Link>
            )}
          </div>

          <Facts
            rows={[
              ['Plan', `${request.user?.plan ?? '-'} · marketing ${request.user?.marketing_plan ?? '-'}`],
              ['Account since', request.user?.created_at ? formatDate(request.user.created_at) : '-'],
              ['Use', USE_CASE[request.use_case]],
              ['Volume', `${request.daily_volume.toLocaleString()}/day, peak ${request.peak_per_hour.toLocaleString()}/hour`],
              [
                'Website',
                // Linked only when http(s): the backend checks this too, but a
                // javascript: URL here would run in the superadmin's session.
                /^https?:\/\//i.test(request.website_url ?? '') ? (
                  <a key="w" href={request.website_url} target="_blank" rel="noreferrer noopener" className="break-all text-accent hover:underline">
                    {request.website_url}
                  </a>
                ) : (
                  <span key="w" className="break-all">{request.website_url}</span>
                ),
              ],
            ]}
          />

          <Block title="What they send">{request.use_case_detail}</Block>
          <Block title="How the list was collected">{request.list_source}</Block>
          <Block title="Unsubscribe">{request.unsubscribe}</Block>

          <div>
            <h4 className="mb-1 text-xs font-medium uppercase tracking-wide text-muted">Sample email</h4>
            <div className="mb-2 font-medium text-text">{request.sample_subject}</div>
            {/* Sandboxed: no scripts, no same-origin, links inert. */}
            <iframe
              title="Sample email"
              sandbox=""
              srcDoc={request.sample_body}
              className="h-72 w-full rounded-lg border border-border bg-white"
            />
          </div>

          {request.review_note && <Block title="Review note">{request.review_note}</Block>}
          {request.revoke_reason && <Block title="Revoked">{request.revoke_reason}</Block>}

          {request.status === 'pending' && (
            <div className="space-y-3 border-t border-border pt-4">
              {error && <div className="rounded-lg bg-danger-soft px-3 py-2 text-danger">{error}</div>}
              <textarea
                className={`${textarea} min-h-[80px]`}
                value={note}
                onChange={(e) => setNote(e.target.value)}
                maxLength={2000}
                placeholder="Note to the customer (required to reject; mailed as written)"
              />
              <div className="flex justify-end gap-2">
                <Button variant="danger" disabled={busy || note.trim().length < 5} onClick={() => decide('reject')}>
                  Reject
                </Button>
                <Button disabled={busy} onClick={() => decide('approve')}>
                  Approve
                </Button>
              </div>
            </div>
          )}
        </div>
      )}
    </SlideOver>
  )
}

function Facts({ rows }) {
  return (
    <dl className="space-y-1.5">
      {rows.map(([k, v]) => (
        <div key={k} className="flex justify-between gap-4">
          <dt className="text-muted">{k}</dt>
          <dd className="text-right text-text">{v}</dd>
        </div>
      ))}
    </dl>
  )
}

function Block({ title, children }) {
  return (
    <div>
      <h4 className="mb-1 text-xs font-medium uppercase tracking-wide text-muted">{title}</h4>
      <p className="whitespace-pre-wrap text-text">{children}</p>
    </div>
  )
}
