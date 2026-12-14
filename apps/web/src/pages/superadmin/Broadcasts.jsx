import { useCallback, useEffect, useState } from 'react'
import { Megaphone, Search } from 'lucide-react'
import api from '../../lib/api'
import { Card, EmptyState, Input, PageHeader } from '../../components/ui'
import SkeletonGroup, { SkeletonTable } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import usePerPage from '../../lib/usePerPage'
import Pager from '../../components/Pager'
import TableCard, { STICKY_HEAD, ViewportPage } from '../../components/TableCard'
import StatusPill from '../../components/StatusPill'
import SearchFilterDropdown from '../../components/SearchFilterDropdown'
import DateRangePicker, { ALL_TIME } from '../../components/DateRangePicker'
import { formatDateTime } from '../../lib/dates'

// Broadcast lifecycle on StatusPill tones - same mapping as the customer list.
const BROADCAST_PILL = {
  draft: { status: 'draft', label: 'Draft' },
  paused: { status: 'paused', label: 'Paused' },
  scheduled: { status: 'accepted', label: 'Scheduled' },
  sending: { status: 'pending', label: 'Sending' },
  sent: { status: 'delivered', label: 'Sent' },
  failed: { status: 'failed', label: 'Failed' },
}

const STATUSES = ['all', 'sending', 'sent', 'failed', 'scheduled', 'draft']
const VIEWS = [
  { key: 'list', label: 'Broadcasts' },
  { key: 'user', label: 'By user' },
  { key: 'domain', label: 'By domain' },
]

// 45s / 3m 12s / 1h 04m - how long a send took.
function formatDuration(seconds) {
  if (seconds == null) return '-'
  if (seconds < 60) return `${seconds}s`
  const h = Math.floor(seconds / 3600)
  const m = Math.floor((seconds % 3600) / 60)
  const s = seconds % 60
  return h > 0 ? `${h}h ${String(m).padStart(2, '0')}m` : `${m}m ${String(s).padStart(2, '0')}s`
}

const perMinute = (v) => (v == null ? '-' : `${v.toLocaleString()}/min`)

// superadmin > Broadcasts: every customer's broadcasts with how long each took
// to send (start = send click or scheduler fire, end = last chunk), plus
// per-user and per-domain totals. Durations come from the server.
export default function SuperadminBroadcasts() {
  const [view, setView] = useState('list')
  const [status, setStatus] = useState('all')
  const [user, setUser] = useState(null)
  const [domain, setDomain] = useState(null)
  const [search, setSearch] = useState('')
  const [range, setRange] = useState(ALL_TIME)
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('superadminBroadcasts', 50)
  const [page, setPage] = useState(null)
  const [summary, setSummary] = useState(null)
  const gate = useSkeletonGate(view === 'list' ? !!page : !!summary)

  // Shared by both requests so the tiles always describe the list below.
  const filterParams = useCallback(() => {
    const params = {}
    if (status !== 'all') params.status = status
    if (user) params.user_id = user.value
    if (domain) params.domain_id = domain.value
    if (search) params.search = search
    if (range.from) params.from = range.from
    if (range.to) params.to = range.to
    return params
  }, [status, user, domain, search, range])

  useEffect(() => {
    if (view !== 'list') return
    const params = { ...filterParams(), page: pageNum, per_page: perPage }
    const t = setTimeout(() => api.get('/superadmin/broadcasts', { params }).then((r) => setPage(r.data)), search ? 300 : 0)
    return () => clearTimeout(t)
  }, [view, filterParams, pageNum, perPage, search])

  useEffect(() => {
    const params = { ...filterParams(), group: view === 'domain' ? 'domain' : 'user' }
    const t = setTimeout(() => api.get('/superadmin/broadcasts/summary', { params }).then((r) => setSummary(r.data.data)), search ? 300 : 0)
    return () => clearTimeout(t)
  }, [view, filterParams, search])

  // Anything that changes the result set goes back to page 1.
  useEffect(() => { setPageNum(1) }, [status, user, domain, search, range])

  const loadUsers = useCallback(
    (q) =>
      api.get('/superadmin/email-metrics/users', { params: { search: q } }).then((r) =>
        r.data.data.map((u) => ({ value: u.id, label: u.email, sub: u.name })),
      ),
    [],
  )

  const loadDomains = useCallback(
    (q) =>
      api
        .get('/superadmin/email-metrics/domains', { params: { search: q, user_id: user?.value } })
        .then((r) => r.data.data.map((d) => ({ value: d.id, label: d.domain, sub: d.user_email, userId: d.user_id }))),
    [user],
  )

  function pickUser(option) {
    setUser(option)
    if (option && domain?.userId && domain.userId !== option.value) setDomain(null)
  }

  // Clicking a group row drills into that user's / domain's broadcasts.
  function drillInto(row) {
    if (view === 'user') setUser({ value: row.id, label: row.label })
    else setDomain({ value: row.id, label: row.label })
    setView('list')
  }

  const t = summary?.totals

  return (
    <ViewportPage>
      <PageHeader
        title="Broadcasts"
        description="Every customer broadcast and how long it took to send"
        action={<DateRangePicker value={range} onChange={setRange} />}
      />

      <div className="mb-4 grid shrink-0 grid-cols-2 gap-3 md:grid-cols-5">
        <Tile label="Finished broadcasts" value={t ? t.broadcasts.toLocaleString() : '…'} />
        <Tile label="Emails sent" value={t ? t.emails_sent.toLocaleString() : '…'} />
        <Tile label="Average duration" value={t ? formatDuration(t.avg_seconds) : '…'} />
        <Tile label="Longest" value={t ? formatDuration(t.broadcasts ? t.max_seconds : null) : '…'} />
        <Tile label="Average speed" value={t ? perMinute(t.per_minute) : '…'} />
      </div>

      <div className="mb-4 flex shrink-0 flex-wrap items-center gap-2">
        <div className="flex items-center gap-1 rounded-lg bg-surface p-0.5">
          {VIEWS.map((v) => (
            <button
              key={v.key}
              onClick={() => setView(v.key)}
              className={`h-7 rounded-md px-3 text-sm transition-colors ${
                view === v.key ? 'bg-accent-soft font-medium text-accent' : 'text-muted hover:text-text'
              }`}
            >
              {v.label}
            </button>
          ))}
        </div>
        <SearchFilterDropdown
          label="user filter"
          allLabel="All users"
          placeholder="Search name or email…"
          value={user?.value ?? null}
          valueLabel={user?.label}
          onChange={pickUser}
          load={loadUsers}
        />
        <SearchFilterDropdown
          label="domain filter"
          allLabel="All domains"
          placeholder="Search domain…"
          value={domain?.value ?? null}
          valueLabel={domain?.label}
          onChange={setDomain}
          load={loadDomains}
        />
        <div className="relative w-full sm:ml-auto sm:w-64">
          <Search className="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted" />
          <Input
            size="sm"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search subject or sender..."
            className="pl-8"
          />
        </div>
      </div>

      {view === 'list' && (
        <div className="mb-4 flex shrink-0 flex-wrap items-center gap-1.5">
          {STATUSES.map((s) => (
            <button
              key={s}
              onClick={() => setStatus(s)}
              className={`h-8 rounded-lg px-3 text-sm capitalize transition-colors ${
                status === s ? 'bg-accent-soft font-medium text-accent' : 'text-muted hover:bg-surface'
              }`}
            >
              {s}
            </button>
          ))}
        </div>
      )}

      {!gate.ready ? (
        gate.showSkeleton && (
          <SkeletonGroup>
            <SkeletonTable cols={6} rows={8} />
          </SkeletonGroup>
        )
      ) : view === 'list' ? (
        <BroadcastList page={page} perPage={perPage} setPerPage={setPerPage} setPageNum={setPageNum} />
      ) : (
        <GroupTable group={view} rows={summary.groups} onPick={drillInto} />
      )}
    </ViewportPage>
  )
}

function Tile({ label, value }) {
  return (
    <Card className="px-4 py-3">
      <div className="text-xs text-muted">{label}</div>
      <div className="mt-0.5 truncate text-lg font-semibold text-text">{value}</div>
    </Card>
  )
}

function BroadcastList({ page, perPage, setPerPage, setPageNum }) {
  if (page.data.length === 0) {
    return <EmptyState icon={Megaphone} title="No broadcasts found" description="Try a different filter or date range." />
  }

  return (
    <>
      <TableCard>
        <table className="w-full text-sm">
          <thead className={STICKY_HEAD}>
            <tr className="border-b border-border text-left text-xs text-muted">
              <th className="px-5 py-2.5 font-medium">Broadcast</th>
              <th className="hidden px-5 py-2.5 font-medium md:table-cell">User / domain</th>
              <th className="px-5 py-2.5 font-medium">Status</th>
              <th className="hidden px-5 py-2.5 text-right font-medium sm:table-cell">Sent</th>
              <th className="hidden px-5 py-2.5 font-medium lg:table-cell">Started</th>
              <th className="px-5 py-2.5 text-right font-medium">Duration</th>
              <th className="hidden px-5 py-2.5 text-right font-medium sm:table-cell">Speed</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-border">
            {page.data.map((b) => (
              <tr key={b.id} className="align-top">
                <td className="max-w-xs px-5 py-3">
                  <div className="truncate text-text">{b.subject || '(no subject)'}</div>
                  <div className="truncate font-mono text-xs text-muted">{b.from_address || '-'}</div>
                  {b.error && <div className="mt-0.5 truncate text-xs text-danger" title={b.error}>{b.error}</div>}
                </td>
                <td className="hidden max-w-[14rem] px-5 py-3 md:table-cell">
                  <div className="truncate text-xs text-text">{b.user?.email || '-'}</div>
                  <div className="truncate text-xs text-muted">{b.domain?.domain || '-'}</div>
                </td>
                <td className="px-5 py-3">
                  <StatusPill {...(BROADCAST_PILL[b.status] || { status: b.status })} />
                </td>
                <td className="hidden whitespace-nowrap px-5 py-3 text-right tabular-nums text-text sm:table-cell">
                  {b.sent_count.toLocaleString()}
                  <span className="text-muted"> / {b.total_recipients.toLocaleString()}</span>
                </td>
                <td className="hidden whitespace-nowrap px-5 py-3 text-xs text-muted lg:table-cell">
                  {b.started_at ? formatDateTime(b.started_at) : b.scheduled_at ? `Scheduled ${formatDateTime(b.scheduled_at)}` : '-'}
                </td>
                <td className="whitespace-nowrap px-5 py-3 text-right tabular-nums text-text">
                  {formatDuration(b.duration_seconds)}
                  {b.status === 'sending' && <div className="text-xs text-muted">running</div>}
                </td>
                <td className="hidden whitespace-nowrap px-5 py-3 text-right tabular-nums text-muted sm:table-cell">
                  {perMinute(b.per_minute)}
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
        noun={['broadcast', 'broadcasts']}
      />
    </>
  )
}

function GroupTable({ group, rows, onPick }) {
  if (rows.length === 0) {
    return <EmptyState icon={Megaphone} title="No finished broadcasts" description="Durations appear once a broadcast has finished sending." />
  }

  return (
    <TableCard>
      <table className="w-full text-sm">
        <thead className={STICKY_HEAD}>
          <tr className="border-b border-border text-left text-xs text-muted">
            <th className="px-5 py-2.5 font-medium">{group === 'domain' ? 'Domain' : 'User'}</th>
            <th className="px-5 py-2.5 text-right font-medium">Broadcasts</th>
            <th className="hidden px-5 py-2.5 text-right font-medium sm:table-cell">Emails sent</th>
            <th className="px-5 py-2.5 text-right font-medium">Total time</th>
            <th className="hidden px-5 py-2.5 text-right font-medium md:table-cell">Average</th>
            <th className="hidden px-5 py-2.5 text-right font-medium md:table-cell">Longest</th>
            <th className="hidden px-5 py-2.5 text-right font-medium lg:table-cell">Speed</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-border">
          {rows.map((r) => (
            <tr key={r.id} onClick={() => onPick(r)} className="cursor-pointer hover:bg-surface-2">
              <td className="max-w-xs px-5 py-3">
                <div className="truncate text-text">{r.label}</div>
                {r.sub && <div className="truncate text-xs text-muted">{r.sub}</div>}
              </td>
              <td className="px-5 py-3 text-right tabular-nums text-text">{r.broadcasts.toLocaleString()}</td>
              <td className="hidden px-5 py-3 text-right tabular-nums text-text sm:table-cell">{r.emails_sent.toLocaleString()}</td>
              <td className="whitespace-nowrap px-5 py-3 text-right tabular-nums text-text">{formatDuration(r.total_seconds)}</td>
              <td className="hidden whitespace-nowrap px-5 py-3 text-right tabular-nums text-muted md:table-cell">{formatDuration(r.avg_seconds)}</td>
              <td className="hidden whitespace-nowrap px-5 py-3 text-right tabular-nums text-muted md:table-cell">{formatDuration(r.max_seconds)}</td>
              <td className="hidden whitespace-nowrap px-5 py-3 text-right tabular-nums text-muted lg:table-cell">{perMinute(r.per_minute)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </TableCard>
  )
}
