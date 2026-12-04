import { pauseSummary } from './PauseDetails'
import { useEffect, useState } from 'react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { Users as UsersIcon, X } from 'lucide-react'
import api from '../../lib/api'
import { EmptyState, Input, PageHeader } from '../../components/ui'
import SkeletonGroup, { SkeletonTable } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import { formatDate, formatDateTime } from '../../lib/dates'
import StatusPill from '../../components/StatusPill'
import usePerPage from '../../lib/usePerPage'
import Pager from '../../components/Pager'
import TableCard, { STICKY_HEAD, ViewportPage } from '../../components/TableCard'
import SortableTh from '../../components/SortableTh'
import { CHANNELS, PAID_CHANNELS, platformLabel, sourceLabel } from '../../lib/signupSource'

// 'shared ip' is not a status: it narrows to accounts whose signup IP is
// shared with any other account (spam triage when you don't know the IP yet).
// 'review' = reputation reviews waiting on an operator (sending continues).
const FILTERS = ['all', 'active', 'review', 'held', 'paused', 'suspended', 'unverified', 'shared ip']

// The direction a column starts in: A-Z for text, biggest or newest first otherwise.
const FIRST_DIR = { name: 'asc', source: 'asc' }

export default function SuperadminUsers() {
  const navigate = useNavigate()
  const [params, setParams] = useSearchParams()
  // URL-backed so the signup-burst Slack alert can deep-link straight here.
  const signupIp = params.get('signup_ip') || ''
  // URL-backed too, so Analytics > Signups by channel can link straight here.
  const channel = params.get('channel') || ''
  const platform = params.get('platform') || ''
  const [page, setPage] = useState(null)
  // Starts from the URL so the signup-hold Slack alert can open the Held tab.
  const [filter, setFilter] = useState(() => (FILTERS.includes(params.get('status')) ? params.get('status') : 'all'))
  const [search, setSearch] = useState('')
  const [sort, setSort] = useState({ key: 'joined', dir: 'desc' })
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('superadminUsers', 25)
  const gate = useSkeletonGate(!!page)

  useEffect(() => {
    const query = { page: pageNum, per_page: perPage, sort: sort.key, dir: sort.dir }
    if (filter === 'shared ip') query.shared_ip = 1
    else if (filter !== 'all') query.status = filter
    if (search) query.search = search
    if (signupIp) query.signup_ip = signupIp
    if (channel) query.channel = channel
    if (platform) query.platform = platform
    let alive = true
    const t = setTimeout(
      () =>
        api
          .get('/superadmin/users', { params: query })
          .then((r) => alive && setPage(r.data))
          .catch(() => {}),
      search ? 300 : 0,
    )
    return () => {
      alive = false
      clearTimeout(t)
    }
  }, [filter, search, pageNum, perPage, signupIp, channel, platform, sort])

  const toggleSort = (key) => {
    setPageNum(1)
    setSort((s) =>
      s.key === key
        ? { key, dir: s.dir === 'asc' ? 'desc' : 'asc' }
        : { key, dir: FIRST_DIR[key] ?? 'desc' },
    )
  }

  const setSource = (key, value) => {
    setPageNum(1)
    const next = new URLSearchParams(params)
    if (value) next.set(key, value)
    else next.delete(key)
    setParams(next)
  }

  const filterByIp = (ip) => {
    setPageNum(1)
    setParams(ip ? { signup_ip: ip } : {})
  }

  return (
    <ViewportPage>
      <PageHeader title="Users" />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="flex flex-wrap gap-1.5">
          {FILTERS.map((f) => (
            <button
              key={f}
              onClick={() => { setFilter(f); setPageNum(1) }}
              className={`rounded-lg px-3 py-1.5 text-sm capitalize transition-colors ${
                filter === f ? 'bg-accent-soft text-accent font-medium' : 'text-muted hover:bg-surface'
              }`}
            >
              {f === 'shared ip' ? 'Shared IP' : f === 'review' ? 'Under review' : f}
            </button>
          ))}
        </div>
        <Input
          value={search}
          onChange={(e) => { setSearch(e.target.value); setPageNum(1) }}
          placeholder="Search name or email..."
          className="max-w-xs"
        />
        <select
          value={channel}
          onChange={(e) => setSource('channel', e.target.value)}
          aria-label="Signup source"
          className="h-9 rounded-lg border border-border bg-surface px-3 text-sm text-text"
        >
          <option value="">All sources</option>
          {Object.entries(CHANNELS).map(([k, label]) => (
            <option key={k} value={k}>
              {label}
            </option>
          ))}
          <option value="unknown">Unknown (before tracking)</option>
        </select>
        {platform && (
          <button
            onClick={() => setSource('platform', null)}
            className="inline-flex items-center gap-1.5 rounded-lg bg-accent-soft px-3 py-1.5 text-sm text-accent"
          >
            Platform {platformLabel(platform)}
            <X className="h-3.5 w-3.5" aria-label="Clear platform filter" />
          </button>
        )}
        {signupIp && (
          <button
            onClick={() => filterByIp(null)}
            className="inline-flex items-center gap-1.5 rounded-lg bg-accent-soft px-3 py-1.5 text-sm text-accent"
          >
            Signup IP <span className="font-mono">{signupIp}</span>
            <X className="h-3.5 w-3.5" aria-label="Clear IP filter" />
          </button>
        )}
      </div>

      {!gate.ready ? (
        gate.showSkeleton && (
          <SkeletonGroup>
            <SkeletonTable cols={8} rows={8} />
          </SkeletonGroup>
        )
      ) : page.data.length === 0 ? (
        <EmptyState icon={UsersIcon} title="No users found" description="Try a different search or filter." />
      ) : (
        <>
          <TableCard>
            <table className="w-full text-sm">
              <thead className={STICKY_HEAD}>
                <tr className="border-b border-border text-left text-xs text-muted">
                  <SortableTh column="name" sort={sort} onSort={toggleSort}>User</SortableTh>
                  <SortableTh column="plan" sort={sort} onSort={toggleSort} className="hidden sm:table-cell">Plan</SortableTh>
                  <SortableTh column="source" sort={sort} onSort={toggleSort} className="hidden md:table-cell">Source</SortableTh>
                  <SortableTh column="status" sort={sort} onSort={toggleSort}>Status</SortableTh>
                  <SortableTh column="today" sort={sort} onSort={toggleSort} className="hidden md:table-cell">Today</SortableTh>
                  <th className="hidden px-5 py-2.5 font-medium lg:table-cell">Signup IP</th>
                  <th className="hidden px-5 py-2.5 font-medium lg:table-cell">Last login IP</th>
                  <SortableTh column="domains" sort={sort} onSort={toggleSort} className="hidden lg:table-cell">Domains</SortableTh>
                  <SortableTh column="joined" sort={sort} onSort={toggleSort} className="hidden lg:table-cell">Joined</SortableTh>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {page.data.map((u) => (
                  <tr
                    key={u.id}
                    onClick={() => navigate(`/superadmin/users/${u.id}`)}
                    className="cursor-pointer hover:bg-surface-2"
                  >
                    <td className="max-w-xs px-5 py-3">
                      <div className="truncate font-medium text-text">{u.name}</div>
                      <div className="truncate text-xs text-muted">{u.email}</div>
                    </td>
                    <td className="hidden px-5 py-3 capitalize text-text sm:table-cell">{u.plan}</td>
                    <td className="hidden max-w-[14rem] px-5 py-3 md:table-cell">
                      <span
                        className={`block truncate text-xs ${PAID_CHANNELS.includes(u.signup_channel) ? 'font-medium text-warning' : 'text-muted'}`}
                        title={sourceLabel(u.signup_channel, u.signup_platform)}
                      >
                        {u.signup_channel ? sourceLabel(u.signup_channel, u.signup_platform) : '—'}
                      </span>
                    </td>
                    <td className="px-5 py-3">
                      <div className="flex flex-wrap items-center gap-1.5">
                        {!u.suspended_at && u.held_at ? (
                          <StatusPill status="pending" label="On hold" />
                        ) : (
                          <StatusPill status={u.suspended_at ? 'suspended' : u.is_paused ? 'paused' : 'active'} />
                        )}
                        {u.under_review && !u.is_paused && !u.suspended_at && <StatusPill status="under_review" />}
                        {!u.email_verified_at && <StatusPill status="pending" label="Unverified" />}
                        {u.signup_ip_count > 1 && !signupIp && (
                          <button
                            onClick={(e) => { e.stopPropagation(); filterByIp(u.signup_ip) }}
                            title={`Show all accounts from ${u.signup_ip}`}
                          >
                            <StatusPill status="pending" label={`${u.signup_ip_count} same IP`} />
                          </button>
                        )}
                      </div>
                      {u.is_paused && !u.suspended_at && (
                        <div className="mt-1 max-w-[16rem] truncate text-xs text-danger/80" title={u.paused_reason || ''}>
                          {pauseSummary(u)}
                        </div>
                      )}
                    </td>
                    <td className="hidden px-5 py-3 md:table-cell">
                      <span className="font-mono text-xs text-text">
                        {u.sends_today} / {u.daily_limit}
                      </span>
                    </td>
                    <td className="hidden px-5 py-3 lg:table-cell">
                      {u.signup_ip ? (
                        <button
                          onClick={(e) => { e.stopPropagation(); filterByIp(u.signup_ip) }}
                          title={`Show all accounts from ${u.signup_ip}`}
                          className="font-mono text-xs text-text hover:text-accent hover:underline"
                        >
                          {u.signup_ip}
                        </button>
                      ) : (
                        <span className="text-xs text-muted">—</span>
                      )}
                    </td>
                    <td className="hidden px-5 py-3 lg:table-cell">
                      {u.last_login_ip ? (
                        <>
                          <div className="font-mono text-xs text-text">{u.last_login_ip}</div>
                          <div className="text-xs text-muted">{formatDateTime(u.last_login_at)}</div>
                        </>
                      ) : (
                        <span className="text-xs text-muted">—</span>
                      )}
                    </td>
                    <td className="hidden px-5 py-3 text-xs text-muted lg:table-cell">{u.domains_count}</td>
                    <td className="hidden px-5 py-3 text-xs text-muted lg:table-cell">
                      {formatDate(u.created_at)}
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
            noun={['user', 'users']}
          />
        </>
      )}
    </ViewportPage>
  )
}
