import { useCallback, useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { Scale } from 'lucide-react'
import api from '../../lib/api'
import { EmptyState, Input, PageHeader } from '../../components/ui'
import SkeletonGroup, { SkeletonTable } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import usePerPage from '../../lib/usePerPage'
import Pager from '../../components/Pager'
import StatusPill from '../../components/StatusPill'
import TableCard, { STICKY_HEAD, ViewportPage } from '../../components/TableCard'
import { formatDateTime } from '../../lib/dates'
import { APPEAL_PILL } from '../../lib/policies'
import { PAUSE_SOURCES } from './PauseDetails'

const TABS = [
  { key: 'open', label: 'Open' },
  { key: 'pending', label: 'Under review' },
  { key: 'needs_info', label: 'Waiting on customer' },
  { key: 'approved', label: 'Approved' },
  { key: 'rejected', label: 'Rejected' },
  { key: 'withdrawn', label: 'Withdrawn' },
  { key: 'all', label: 'All' },
]

function age(iso) {
  const h = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 36e5))
  return h < 48 ? `${h}h` : `${Math.round(h / 24)}d`
}

// Trust & Safety appeal queue. Oldest open appeal first.
export default function SuperadminAppeals() {
  const [params, setParams] = useSearchParams()
  const status = params.get('status') || 'open'
  const [search, setSearch] = useState(params.get('q') || '')
  const [result, setResult] = useState(null)
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('superadminAppeals', 25)
  const gate = useSkeletonGate(!!result)

  const load = useCallback(() => {
    const q = { status, page: pageNum, per_page: perPage }
    if (search.trim()) q.q = search.trim()
    return api.get('/superadmin/appeals', { params: q }).then((r) => setResult(r.data))
  }, [status, pageNum, perPage, search])

  useEffect(() => {
    const t = setTimeout(load, search ? 300 : 0)
    return () => clearTimeout(t)
  }, [load, search])

  function setStatus(key) {
    const next = new URLSearchParams(params)
    next.set('status', key)
    setParams(next, { replace: true })
    setPageNum(1)
  }

  const page = result ? { current_page: result.meta.current_page, last_page: result.meta.last_page, total: result.meta.total } : null

  return (
    <ViewportPage>
      <PageHeader title="Appeals" description="Customers asking for a pause or suspension to be lifted. Oldest open appeal first." />

      <div className="mb-4 flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
        <div className="flex flex-wrap gap-1.5">
          {TABS.map((t) => (
            <button
              key={t.key}
              type="button"
              onClick={() => setStatus(t.key)}
              className={`h-8 rounded-lg px-3 text-sm transition-colors ${
                status === t.key ? 'bg-accent text-accent-fg' : 'bg-surface-2 text-muted hover:text-text'
              }`}
            >
              {t.label}
              {result?.counts?.[t.key] !== undefined && t.key !== 'all' && (
                <span className="ml-1.5 font-mono text-xs opacity-80">{result.counts[t.key]}</span>
              )}
            </button>
          ))}
        </div>
        <Input
          size="sm"
          value={search}
          onChange={(e) => {
            setSearch(e.target.value)
            setPageNum(1)
          }}
          placeholder="Reference, email or account id…"
          className="lg:max-w-xs"
        />
      </div>

      {!gate.ready ? (
        gate.showSkeleton && (
          <SkeletonGroup>
            <SkeletonTable cols={6} rows={6} />
          </SkeletonGroup>
        )
      ) : result.data.length === 0 ? (
        <EmptyState icon={Scale} title="No appeals here" description={search ? 'Nothing matches that search.' : 'The queue is clear.'} />
      ) : (
        <>
          <TableCard>
            <table className="w-full text-sm">
              <thead className={STICKY_HEAD}>
                <tr className="border-b border-border text-left text-xs text-muted">
                  <th className="px-5 py-2.5 font-medium">Reference</th>
                  <th className="px-5 py-2.5 font-medium">Account</th>
                  <th className="hidden px-5 py-2.5 font-medium md:table-cell">Restriction</th>
                  <th className="hidden px-5 py-2.5 font-medium lg:table-cell">Submitted</th>
                  <th className="px-5 py-2.5 font-medium">Age</th>
                  <th className="px-5 py-2.5 font-medium">Status</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {result.data.map((a) => (
                  <tr key={a.id} className="hover:bg-surface-2/40">
                    <td className="px-5 py-3">
                      <Link to={`/superadmin/appeals/${a.id}`} className="font-mono text-xs text-accent hover:underline">
                        {a.reference}
                      </Link>
                    </td>
                    <td className="max-w-[220px] px-5 py-3">
                      <div className="truncate text-text">{a.account?.email}</div>
                      <div className="text-xs text-muted">
                        #{a.account?.id} · {a.account?.plan}
                      </div>
                    </td>
                    <td className="hidden px-5 py-3 md:table-cell">
                      <div className="text-text">{a.restriction?.type === 'suspend' ? 'Suspension' : 'Pause'}</div>
                      <div className="text-xs text-muted">{PAUSE_SOURCES[a.restriction?.source] ?? a.restriction?.source}</div>
                    </td>
                    <td className="hidden whitespace-nowrap px-5 py-3 text-xs text-muted lg:table-cell">{formatDateTime(a.created_at)}</td>
                    <td className="px-5 py-3 font-mono text-xs text-muted">{age(a.created_at)}</td>
                    <td className="px-5 py-3">
                      <StatusPill status={APPEAL_PILL[a.status] ?? a.status} />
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
            noun={['appeal', 'appeals']}
          />
        </>
      )}
    </ViewportPage>
  )
}
