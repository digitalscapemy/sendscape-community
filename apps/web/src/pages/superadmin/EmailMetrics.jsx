import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import api from '../../lib/api'
import { Card } from '../../components/ui'
import SkeletonGroup, { Skeleton, SkeletonList, SkeletonStatCards } from '../../components/Skeleton'
import StatTile from '../../components/StatTile'
import LineChart from '../../components/charts/LineChart'
import LoadError from '../../components/LoadError'
import useSkeletonGate from '../../lib/useSkeletonGate'
import SearchFilterDropdown from '../../components/SearchFilterDropdown'
import FilterDropdown from '../../components/FilterDropdown'
import { Gauge, RangeDropdown } from '../../components/OverviewKit'
import { chartSeries, deltaOf, rangeOf } from '../../lib/overviewStats'
import { STAT_ICONS } from '../../lib/statIcons'

// AWS's account-level limits, drawn on the gauges like the customer Overview.
const BOUNCE_LIMIT = 0.05
const COMPLAINT_LIMIT = 0.001

// superadmin > Email metrics: the customer Overview's tiles + chart across the
// whole platform, narrowed by user and/or sending domain. Same maths
// (AccountStats::sendsFor) - sandbox sends are out, refusals sit in Failed and
// outside every rate.
export default function EmailMetrics() {
  const [range, setRange] = useState('month')
  // { value, label } so the trigger can name the pick without refetching it.
  const [user, setUser] = useState(null)
  const [domain, setDomain] = useState(null)
  // SES region id (e.g. ap-southeast-1); null = every region.
  const [region, setRegion] = useState(null)
  const [stats, setStats] = useState(null)
  const [error, setError] = useState(null)
  const [attempt, setAttempt] = useState(0)
  const gate = useSkeletonGate(!!stats)

  useEffect(() => {
    let alive = true
    const params = rangeOf(range).params()
    if (user) params.user_id = user.value
    if (domain) params.domain_id = domain.value
    if (region) params.region = region
    setError(null)
    api
      .get('/superadmin/email-metrics', { params })
      .then((r) => alive && setStats(r.data.data))
      .catch((e) => alive && setError(e))
    return () => {
      alive = false
    }
  }, [range, user, domain, region, attempt])

  const loadUsers = useCallback(
    (search) =>
      api.get('/superadmin/email-metrics/users', { params: { search } }).then((r) =>
        r.data.data.map((u) => ({ value: u.id, label: u.email, sub: u.name })),
      ),
    [],
  )

  const loadDomains = useCallback(
    (search) =>
      api
        .get('/superadmin/email-metrics/domains', { params: { search, user_id: user?.value } })
        .then((r) => r.data.data.map((d) => ({ value: d.id, label: d.domain, sub: d.user_email, userId: d.user_id }))),
    [user],
  )

  // A domain belongs to one user: picking another user drops a foreign domain.
  function pickUser(option) {
    setUser(option)
    if (option && domain?.userId && domain.userId !== option.value) setDomain(null)
  }

  const t = stats?.totals

  // Keep the last list we saw so the picker does not empty while a filtered
  // request is in flight.
  const [regionList, setRegionList] = useState([])
  useEffect(() => {
    if (stats?.regions) setRegionList(stats.regions)
  }, [stats])
  const regionName = (r) => `${r.flag ? `${r.flag} ` : ''}${r.label}`
  const regionOptions = [{ value: null, label: 'All regions' }, ...regionList.map((r) => ({ value: r.id, label: regionName(r) }))]
  const regionLabel = region ? (regionList.find((r) => r.id === region)?.label ?? region) : null
  const p = stats?.previous

  // A tile opens Send Log on that status, scoped to the same user, domain and days.
  const logsLink = (status) => {
    const qs = new URLSearchParams()
    if (status !== 'all') qs.set('status', status)
    if (user) qs.set('user', user.value)
    if (domain) qs.set('domain', domain.value)
    if (region) qs.set('region', region)
    qs.set('from', stats.days[0])
    qs.set('to', stats.days[stats.days.length - 1])
    return `/superadmin/emails?${qs}`
  }

  return (
    // Fills <main> on xl so the dashboard sits inside the viewport, like the
    // customer Overview; below xl it flows and the page scrolls.
    <div className="flex min-h-0 flex-col xl:flex-1">
      <div className="mb-4 flex shrink-0 flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
        <div className="min-w-0">
          <h1 className="truncate text-xl font-semibold text-text">Email metrics</h1>
          <p className="mt-1 text-sm text-muted">
            Every email sent through the platform{user ? ` by ${user.label}` : ''}
            {domain ? ` from ${domain.label}` : ''}
            {regionLabel ? ` in ${regionLabel}` : ''}.
          </p>
        </div>
        <div className="flex shrink-0 flex-wrap items-center gap-2">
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
          <FilterDropdown
            label="region filter"
            options={regionOptions}
            value={region}
            onChange={setRegion}
          />
          <RangeDropdown range={range} onChange={setRange} days={stats?.days} />
        </div>
      </div>

      {error && !stats ? (
        <LoadError error={error} onRetry={() => setAttempt((n) => n + 1)} title="Email metrics" />
      ) : (
        <div className="grid min-h-0 gap-4 xl:flex-1 xl:grid-cols-[minmax(0,1fr)_320px] xl:grid-rows-[auto_minmax(0,1fr)]">
          {/* Stat tiles - each opens Send Log filtered to that status. */}
          <div className="grid grid-cols-2 gap-4 lg:grid-cols-3">
            {gate.ready ? (
              [
                {
                  status: 'all',
                  image: STAT_ICONS.sent,
                  label: 'Emails Sent',
                  value: t.sent,
                  delta: p ? deltaOf(t.sent, p.sent) : null,
                  deltaLabel: 'vs previous period',
                },
                { status: 'delivered', image: STAT_ICONS.delivered, label: 'Delivered', value: t.delivered, sub: `${(t.delivery_rate * 100).toFixed(1)}% delivery rate` },
                {
                  status: 'accepted',
                  image: STAT_ICONS.accepted,
                  label: 'Accepted',
                  value: t.accepted + (t.delayed ?? 0),
                  sub: t.delayed > 0 ? `in transit · ${t.delayed.toLocaleString()} delayed` : 'in transit',
                },
                { status: 'bounced', image: STAT_ICONS.bounced, label: 'Bounced', value: t.bounced, sub: `${(t.bounce_rate * 100).toFixed(2)}% total · ${(t.hard_bounce_rate * 100).toFixed(2)}% hard · ${(t.soft_bounce_rate * 100).toFixed(2)}% soft` },
                { status: 'complained', image: STAT_ICONS.complained, label: 'Complaints', value: t.complained, sub: `${(t.complaint_rate * 100).toFixed(2)}% complaint rate` },
                { status: 'failed', image: STAT_ICONS.failed, label: 'Failed', value: t.failed, sub: 'not sent' },
              ].map(({ status, value, ...tile }) => (
                <Link
                  key={status}
                  to={logsLink(status)}
                  className="min-w-0 rounded-2xl transition-shadow hover:ring-1 hover:ring-border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                >
                  <StatTile {...tile} value={value.toLocaleString()} />
                </Link>
              ))
            ) : (
              gate.showSkeleton && (
                <SkeletonGroup className="col-span-full">
                  <SkeletonStatCards count={6} className="grid-cols-2 lg:grid-cols-3" />
                </SkeletonGroup>
              )
            )}
          </div>

          {/* Reputation for the selected period and scope. */}
          <Card className="p-5">
            <div className="mb-3 flex items-center justify-between">
              <h3 className="text-sm font-medium text-text">Reputation</h3>
              <span className="text-xs text-muted">{rangeOf(range).label}</span>
            </div>
            {gate.ready ? (
              <>
                <div className="space-y-3">
                  <Gauge label="Total bounce rate" value={t.bounce_rate} limit={BOUNCE_LIMIT} />
                  <Gauge label="Hard bounce rate" value={t.hard_bounce_rate} limit={BOUNCE_LIMIT} />
                  <Gauge label="Soft bounce rate" value={t.soft_bounce_rate} limit={BOUNCE_LIMIT} />
                  <Gauge label="Complaint rate" value={t.complaint_rate} limit={COMPLAINT_LIMIT} />
                </div>
                <p className="mt-3 text-xs text-muted">
                  {t.sent.toLocaleString()} sends in this period: {t.hard_bounced.toLocaleString()} hard
                  and {t.soft_bounced.toLocaleString()} soft bounces. Hard is what AWS and the account
                  gauges in Overview measure; soft (full mailbox, expired) does not count against reputation.
                </p>
              </>
            ) : (
              gate.showSkeleton && (
                <SkeletonGroup className="space-y-3">
                  <Skeleton className="h-6 w-full" />
                  <Skeleton className="h-6 w-full" />
                </SkeletonGroup>
              )
            )}
          </Card>

          {/* Email performance chart */}
          <Card className="flex min-h-0 flex-col p-5">
            <div className="mb-1 flex shrink-0 items-center justify-between">
              <h3 className="text-sm font-medium text-text">Email performance</h3>
              <span className="text-xs text-muted">{rangeOf(range).label}</span>
            </div>
            {gate.ready ? (
              <LineChart fill days={stats.days} series={chartSeries(stats)} />
            ) : (
              gate.showSkeleton && (
                <SkeletonGroup>
                  <Skeleton className="h-full min-h-[180px] w-full" />
                </SkeletonGroup>
              )
            )}
          </Card>

          {/* Equal thirds, together as tall as the chart beside them. */}
          <div className="grid min-h-0 gap-4 xl:grid-rows-3">
            <TopList
              title="By region"
              rows={stats?.by_region}
              ready={gate.ready}
              showSkeleton={gate.showSkeleton}
              empty="No sends in this period."
              rowLabel={regionName}
              onPick={(r) => setRegion(r.id === region ? null : r.id)}
              activeId={region}
            />
            <TopList
              title="Top senders"
              rows={stats?.top_users}
              ready={gate.ready}
              showSkeleton={gate.showSkeleton}
              empty="No sends in this period."
              rowLabel={(r) => r.email ?? `User #${r.id}`}
              onPick={(r) => pickUser({ value: r.id, label: r.email ?? `User #${r.id}` })}
              activeId={user?.value}
            />
            <TopList
              title="Top domains"
              rows={stats?.top_domains}
              ready={gate.ready}
              showSkeleton={gate.showSkeleton}
              empty="No domain sends in this period."
              rowLabel={(r) => r.domain ?? `Domain #${r.id}`}
              onPick={(r) => setDomain({ value: r.id, label: r.domain ?? `Domain #${r.id}`, userId: r.user_id })}
              activeId={domain?.value}
              mono
            />
          </div>
        </div>
      )}
    </div>
  )
}

// Top five by real sends; a row click narrows the page to it. The bounce rate
// turns red past the AWS limit so the account dragging the platform stands out.
function TopList({ title, rows, ready, showSkeleton, empty, rowLabel, onPick, activeId, mono = false }) {
  return (
    <Card className="flex min-h-0 flex-col p-5">
      <div className="mb-3 flex shrink-0 items-center justify-between">
        <h3 className="text-sm font-medium text-text">{title}</h3>
        <span className="flex items-baseline gap-2 text-xs text-muted">
          <span>Sent</span>
          <span className="w-12 text-right">Bounce</span>
        </span>
      </div>
      {!ready ? (
        showSkeleton && (
          <SkeletonGroup>
            <SkeletonList rows={3} />
          </SkeletonGroup>
        )
      ) : rows.length === 0 ? (
        <p className="py-2 text-sm text-muted">{empty}</p>
      ) : (
        <ul className="-mx-2 min-h-0 space-y-0.5 overflow-y-auto">
          {rows.map((r) => (
            <li key={r.id}>
              <button
                onClick={() => onPick(r)}
                className={`flex w-full items-center justify-between gap-3 rounded-lg px-2 py-1.5 text-left transition-colors hover:bg-surface-2 ${
                  r.id === activeId ? 'bg-surface-2' : ''
                }`}
              >
                <span className={`truncate text-text ${mono ? 'font-mono text-xs' : 'text-sm'}`}>{rowLabel(r)}</span>
                <span className="flex shrink-0 items-baseline gap-2 font-mono text-xs">
                  <span className="text-text">{r.sent.toLocaleString()}</span>
                  <span className={`w-12 text-right ${r.bounce_rate > BOUNCE_LIMIT ? 'text-danger' : 'text-muted'}`}>
                    {(r.bounce_rate * 100).toFixed(1)}%
                  </span>
                </span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </Card>
  )
}
