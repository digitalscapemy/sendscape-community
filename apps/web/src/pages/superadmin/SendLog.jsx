import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { Mail, Search, X } from 'lucide-react'
import api from '../../lib/api'
import { EmptyState, Input, PageHeader } from '../../components/ui'
import SkeletonGroup, { SkeletonTable } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import usePerPage from '../../lib/usePerPage'
import Pager from '../../components/Pager'
import TableCard, { STICKY_HEAD, ViewportPage } from '../../components/TableCard'
import { formatDateTime } from '../../lib/dates'
import StatusPill from '../../components/StatusPill'
import { sendReason } from '../../lib/sendStatus'
import SlideOver from '../../components/SlideOver'
import SendTimeline from '../../components/SendTimeline'
import CopyableMono from '../../components/CopyableMono'
import DateRangePicker, { ALL_TIME } from '../../components/DateRangePicker'
import { channelLabel } from '../../lib/channels'

const FILTERS = ['all', 'accepted', 'delivered', 'bounced', 'complained', 'failed']

export default function SuperadminSendLog() {
  const [searchParams, setSearchParams] = useSearchParams()
  const userId = searchParams.get('user')
  const domainId = searchParams.get('domain')
  const region = searchParams.get('region')
  const [page, setPage] = useState(null)
  // Email metrics tiles link here with status + days in the URL; read once.
  const [filter, setFilter] = useState(() => {
    const s = searchParams.get('status')
    return FILTERS.includes(s) ? s : 'all'
  })
  const [search, setSearch] = useState('')
  const [range, setRange] = useState(() => {
    const from = searchParams.get('from')
    const to = searchParams.get('to')
    return from || to ? { preset: 'custom', from, to } : ALL_TIME
  })
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('superadminSendLogs', 50)
  const [selected, setSelected] = useState(null)
  const gate = useSkeletonGate(!!page)

  useEffect(() => {
    const params = { page: pageNum, per_page: perPage }
    if (filter !== 'all') params.status = filter
    if (userId) params.user_id = userId
    if (domainId) params.domain_id = domainId
    if (region) params.region = region
    if (search) params.search = search
    if (range.from) params.from = range.from
    if (range.to) params.to = range.to
    let alive = true
    const t = setTimeout(
      () =>
        api
          .get('/superadmin/send-logs', { params })
          .then((r) => alive && setPage(r.data))
          .catch(() => {}),
      search ? 300 : 0,
    )
    return () => {
      alive = false
      clearTimeout(t)
    }
  }, [filter, userId, domainId, region, search, range, pageNum, perPage])

  // The user/domain chips come from the URL, so reset paging when they change too.
  useEffect(() => { setPageNum(1) }, [userId, domainId, region])

  function clearParam(key) {
    setSearchParams((prev) => {
      const next = new URLSearchParams(prev)
      next.delete(key)
      return next
    })
  }

  return (
    <ViewportPage>
      <PageHeader
        title="Send log"
        action={<DateRangePicker value={range} onChange={(v) => { setRange(v); setPageNum(1) }} />}
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="flex flex-wrap items-center gap-1.5">
          {FILTERS.map((f) => (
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
          {userId && (
            <button
              onClick={() => clearParam('user')}
              className="ml-2 inline-flex h-8 items-center gap-1 rounded-lg bg-surface-2 px-3 text-sm text-text"
            >
              User #{userId}
              <X className="h-3.5 w-3.5" />
            </button>
          )}
          {domainId && (
            <button
              onClick={() => clearParam('domain')}
              className="ml-2 inline-flex h-8 items-center gap-1 rounded-lg bg-surface-2 px-3 text-sm text-text"
            >
              Domain #{domainId}
              <X className="h-3.5 w-3.5" />
            </button>
          )}
          {region && (
            <button
              onClick={() => clearParam('region')}
              className="ml-2 inline-flex h-8 items-center gap-1 rounded-lg bg-surface-2 px-3 text-sm text-text"
            >
              Region {region}
              <X className="h-3.5 w-3.5" />
            </button>
          )}
        </div>
        <div className="relative w-full sm:ml-auto sm:w-64">
          <Search className="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted" />
          <Input
            size="sm"
            value={search}
            onChange={(e) => { setSearch(e.target.value); setPageNum(1) }}
            placeholder="Search recipient..."
            className="pl-8"
          />
        </div>
      </div>

      {!gate.ready ? (
        gate.showSkeleton && (
          <SkeletonGroup>
            <SkeletonTable cols={5} rows={8} />
          </SkeletonGroup>
        )
      ) : page.data.length === 0 ? (
        <EmptyState
          icon={Mail}
          title="No emails found"
          description={filter !== 'all' || search || userId || domainId || region || range.from ? 'Try a different search or filter.' : 'Sent messages will appear here.'}
        />
      ) : (
        <>
        <TableCard>
          <table className="w-full text-sm">
            <thead className={STICKY_HEAD}>
              <tr className="border-b border-border text-left text-xs text-muted">
                <th className="px-5 py-2.5 font-medium">User</th>
                <th className="px-5 py-2.5 font-medium">Recipient</th>
                <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Subject</th>
                <th className="px-5 py-2.5 font-medium">Status</th>
                <th className="hidden px-5 py-2.5 font-medium md:table-cell">Reason</th>
                <th className="hidden px-5 py-2.5 font-medium lg:table-cell">Source</th>
                <th className="hidden px-5 py-2.5 font-medium md:table-cell">Sent</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-border">
              {page.data.map((row) => (
                <tr
                  key={row.id}
                  onClick={() => setSelected(row)}
                  className="cursor-pointer hover:bg-surface-2"
                >
                  <td className="max-w-[10rem] truncate px-5 py-3 text-xs text-muted">
                    {row.user?.email || '-'}
                  </td>
                  <td className="px-5 py-3 font-mono text-xs text-text">{row.to_address}</td>
                  <td className="hidden max-w-xs truncate px-5 py-3 text-text sm:table-cell">
                    {row.subject || '-'}
                  </td>
                  <td className="px-5 py-3">
                    <StatusPill status={row.status} />
                  </td>
                  <td className="hidden max-w-[16rem] truncate px-5 py-3 text-xs text-muted md:table-cell" title={sendReason(row)}>
                    {sendReason(row) || '-'}
                  </td>
                  <td className="hidden px-5 py-3 text-xs text-muted lg:table-cell">{channelLabel(row.channel)}</td>
                  <td className="hidden px-5 py-3 text-xs text-muted md:table-cell">
                    {formatDateTime(row.created_at)}
                  </td>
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
          noun={['email', 'emails']}
        />
        </>
      )}

      <SlideOver open={!!selected} onClose={() => setSelected(null)} title="Email details">
        {selected && (
          <div className="space-y-4 text-sm">
            <Row label="Status">
              <span className="inline-flex flex-wrap items-center gap-2">
                <StatusPill status={selected.status} />
                {(selected.status === 'accepted' || selected.status === 'delayed') && (
                  <span className="text-xs text-muted">{sendReason(selected)}</span>
                )}
                {selected.bounce_type && <span className="text-xs text-muted">{selected.bounce_type}</span>}
                {selected.bounce_sub_type && <span className="text-xs text-muted">{selected.bounce_sub_type}</span>}
              </span>
            </Row>
            {selected.user && (
              <Row label="User">
                <Link
                  to={`/superadmin/users/${selected.user.id}`}
                  className="text-accent hover:underline"
                  onClick={() => setSelected(null)}
                >
                  {selected.user.email}
                </Link>
              </Row>
            )}
            <Row label="To">
              <span className="font-mono text-text">{selected.to_address}</span>
            </Row>
            <Row label="From">
              <span className="font-mono text-text">{selected.from_address}</span>
            </Row>
            <Row label="Subject">
              <span className="text-text">{selected.subject || '-'}</span>
            </Row>
            <Row label="Channel">
              <span className="text-text">{channelLabel(selected.channel)}</span>
            </Row>
            {selected.ses_message_id && (
              <Row label="Message ID">
                <CopyableMono value={selected.ses_message_id} truncate />
              </Row>
            )}
            {selected.error && (
              <Row label="Error">
                <span className="text-danger">{selected.error}</span>
              </Row>
            )}
            <Row label="Sent at">
              <span className="text-text">{formatDateTime(selected.created_at)}</span>
            </Row>
            <SendTimeline log={selected} events={null} />
          </div>
        )}
      </SlideOver>
    </ViewportPage>
  )
}

function Row({ label, children }) {
  return (
    <div>
      <div className="mb-1 text-xs text-muted">{label}</div>
      {children}
    </div>
  )
}
