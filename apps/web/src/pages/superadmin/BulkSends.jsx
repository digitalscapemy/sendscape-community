import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { Layers } from 'lucide-react'
import api from '../../lib/api'
import { Button, EmptyState, Modal, PageHeader } from '../../components/ui'
import SkeletonGroup, { SkeletonTable } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import usePerPage from '../../lib/usePerPage'
import Pager from '../../components/Pager'
import TableCard, { STICKY_HEAD, ViewportPage } from '../../components/TableCard'
import LoadError from '../../components/LoadError'
import StatusPill from '../../components/StatusPill'
import { formatDateTime } from '../../lib/dates'

// Blasts through the API, MCP, SMTP and automations (backend BulkGate +
// sends:bulk-watch). Proven and fast-lane accounts are only watched; the
// rest go out in waves, and a wave that bounces badly holds the stream here
// until an operator releases its queued mail or cancels it (quota refunded).
const STREAM_PILL = {
  watch: { status: 'disabled', label: 'Watching' },
  staged: { status: 'queued', label: 'In waves' },
  passed: { status: 'verified', label: 'Passed' },
  held: { status: 'paused', label: 'Held' },
  released: { status: 'enabled', label: 'Released' },
  cancelled: { status: 'void', label: 'Cancelled' },
  ended: { status: 'closed', label: 'Ended' },
}

const FILTERS = [
  { key: 'active', label: 'Active' },
  { key: 'held', label: 'Held' },
  { key: '', label: 'All' },
]

export default function SuperadminBulkSends() {
  const [page, setPage] = useState(null)
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('superadminBulkSends', 25)
  const [filter, setFilter] = useState('active')
  const [acting, setActing] = useState(null)
  const [loadError, setLoadError] = useState(null)
  const gate = useSkeletonGate(!!page)

  const load = useCallback(() => {
    setLoadError(null)
    const params = { page: pageNum, per_page: perPage }
    if (filter) params.status = filter
    return api
      .get('/superadmin/send-streams', { params })
      .then((r) => setPage(r.data))
      .catch((err) => setLoadError(err))
  }, [pageNum, perPage, filter])

  useEffect(() => {
    load()
  }, [load])

  return (
    <ViewportPage>
      <PageHeader
        title="Bulk sends"
        description="The same email to many people through the API, MCP, SMTP or automations. Unproven accounts send these in waves; a bad wave is held here."
      />

      <div className="mb-4 flex flex-wrap gap-2">
        {FILTERS.map((f) => (
          <button
            key={f.key || 'all'}
            type="button"
            onClick={() => {
              setFilter(f.key)
              setPageNum(1)
            }}
            className={`rounded-full px-3 py-1 text-xs font-medium ${
              filter === f.key ? 'bg-accent-soft text-accent' : 'bg-surface-2 text-muted hover:text-text'
            }`}
          >
            {f.label}
            {f.key && page?.counts?.[f.key] != null ? ` · ${page.counts[f.key]}` : ''}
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
        <EmptyState icon={Layers} title="No bulk sends" description="Nothing list-shaped has gone through the transactional doors." />
      ) : (
        <>
          <TableCard>
            <table className="w-full text-sm">
              <thead className={STICKY_HEAD}>
                <tr className="border-b border-border text-left text-xs text-muted">
                  <th className="px-5 py-2.5 font-medium">Account</th>
                  <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Subject</th>
                  <th className="px-5 py-2.5 font-medium">Status</th>
                  <th className="hidden px-5 py-2.5 font-medium md:table-cell">Sent</th>
                  <th className="hidden px-5 py-2.5 font-medium lg:table-cell">Last seen</th>
                  <th className="px-5 py-2.5" />
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {page.data.map((s) => (
                  <tr key={s.id}>
                    <td className="max-w-[14rem] truncate px-5 py-3 text-text">
                      {s.user ? (
                        <Link to={`/superadmin/users/${s.user.id}`} className="hover:underline">
                          {s.user.email}
                        </Link>
                      ) : (
                        '-'
                      )}
                    </td>
                    <td className="hidden max-w-xs truncate px-5 py-3 text-muted sm:table-cell" title={s.reason || ''}>
                      {s.scope === 'account' ? <span className="italic">Whole account</span> : s.subject_sample || '(no subject)'}
                      {s.reason && <div className="truncate text-xs text-danger">{s.reason}</div>}
                    </td>
                    <td className="px-5 py-3">
                      <StatusPill {...(STREAM_PILL[s.status] || { status: s.status })} />
                      {s.status === 'staged' && <div className="mt-1 text-xs text-muted">Wave {s.wave}</div>}
                    </td>
                    <td className="hidden px-5 py-3 text-xs text-muted md:table-cell">
                      {s.sent.toLocaleString()}
                      {s.queued > 0 && <div>{s.queued.toLocaleString()} queued</div>}
                    </td>
                    <td className="hidden px-5 py-3 text-xs text-muted lg:table-cell">{formatDateTime(s.last_seen_at)}</td>
                    <td className="px-5 py-3 text-right">
                      {['staged', 'held', 'passed'].includes(s.status) && (
                        <div className="flex justify-end gap-1">
                          <Button size="sm" variant="ghost" onClick={() => setActing({ stream: s, action: 'release' })}>
                            Release
                          </Button>
                          <Button size="sm" variant="ghost" onClick={() => setActing({ stream: s, action: 'cancel' })}>
                            Cancel
                          </Button>
                        </div>
                      )}
                    </td>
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
            noun={['bulk send', 'bulk sends']}
          />
        </>
      )}

      <ActionModal
        acting={acting}
        onClose={() => setActing(null)}
        onDone={() => {
          setActing(null)
          load()
        }}
      />
    </ViewportPage>
  )
}

function ActionModal({ acting, onClose, onDone }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const release = acting?.action === 'release'

  async function run() {
    setError('')
    setBusy(true)
    try {
      await api.post(`/superadmin/send-streams/${acting.stream.id}/${acting.action}`)
      onDone()
    } catch (err) {
      setError(err.response?.data?.message || 'That did not work.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={!!acting} onClose={onClose} title={release ? 'Release this bulk send?' : 'Cancel this bulk send?'}>
      {error && <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      <p className="mb-4 text-sm text-muted">
        {release
          ? 'Its queued mail goes out without waves, and later mail with this subject is not staged. The account review stays open.'
          : 'Its queued mail is refused and the quota refunded. The customer sees the emails as rejected.'}
      </p>
      <div className="flex justify-end gap-2">
        <Button variant="ghost" onClick={onClose}>
          Back
        </Button>
        <Button variant={release ? 'primary' : 'danger'} onClick={run} disabled={busy}>
          {release ? 'Release' : 'Cancel send'}
        </Button>
      </div>
    </Modal>
  )
}
