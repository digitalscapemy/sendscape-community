import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { dash } from '../lib/paths'
import { AlertTriangle, Ticket } from 'lucide-react'
import api from '../lib/api'
import useOverview from '../lib/useOverview'
import { formatDate } from '../lib/dates'
import { overallDomainPill } from '../lib/domainStatus'
import { Card } from '../components/ui'
import SkeletonGroup, {
  Skeleton,
  SkeletonList,
  SkeletonPageHeader,
  SkeletonStatCards,
  SkeletonTable,
} from '../components/Skeleton'
import QuotaBar from '../components/QuotaBar'
import StatusPill from '../components/StatusPill'
import StatTile from '../components/StatTile'
import LineChart from '../components/charts/LineChart'
import { useAuth } from '../auth/AuthContext'
import useSkeletonGate from '../lib/useSkeletonGate'
import { Gauge, RangeDropdown } from '../components/OverviewKit'
import { chartSeries, deltaOf, rangeOf } from '../lib/overviewStats'
import FilterDropdown from '../components/FilterDropdown'
import { filtersToParams } from '../lib/emailFilters'
import { isCloud } from '../edition'

export default function Overview() {
  const { user, account } = useAuth()
  const { data } = useOverview()
  const [range, setRange] = useState('month')
  const [domainId, setDomainId] = useState(null)
  const [stats, setStats] = useState(null)
  const [domains, setDomains] = useState(null)
  const gate = useSkeletonGate(!!data)
  const statsGate = useSkeletonGate(!!stats)
  const domainsGate = useSkeletonGate(!!domains)

  useEffect(() => {
    let alive = true
    const params = rangeOf(range).params()
    if (domainId) params.domain_id = domainId
    api.get('/stats/sends', { params }).then((r) => alive && setStats(r.data.data))
    return () => {
      alive = false
    }
  }, [range, domainId])

  useEffect(() => {
    let alive = true
    api.get('/domains').then((r) => alive && setDomains(r.data.data))
    return () => {
      alive = false
    }
  }, [])

  if (!gate.ready) {
    return !gate.showSkeleton ? null : (
      <SkeletonGroup>
        <SkeletonPageHeader action description={false} />
        <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_320px]">
          <div className="min-w-0 space-y-4">
            <SkeletonStatCards count={6} className="grid-cols-2 lg:grid-cols-3" />
            <Card className="p-5">
              <Skeleton className="mb-4 h-4 w-36" />
              <Skeleton className="h-full min-h-[180px] w-full" />
            </Card>
            <SkeletonTable cols={4} rows={5} />
          </div>
          <div className="min-w-0 space-y-4">
            <SkeletonList rows={3} />
            <SkeletonList rows={2} />
            <SkeletonList rows={4} />
          </div>
        </div>
      </SkeletonGroup>
    )
  }

  const firstName = (user?.name || '').split(' ')[0]
  const t = stats?.totals
  const p = stats?.previous

  // A tile opens Logs on that status, scoped to the same domain and days.
  const logsLink = (status) => {
    const qs = filtersToParams({
      status,
      domainId,
      range: { preset: 'custom', from: stats.days[0], to: stats.days[stats.days.length - 1] },
    }).toString()
    return `${dash(account, '/emails')}?${qs}`
  }

  return (
    // xl:flex-1 + min-h-0 makes this fill <main> exactly, so the dashboard sits
    // inside the viewport with nothing to scroll. Below xl it is a normal block
    // and the page scrolls - no phone shows all of this at once.
    <div className="flex min-h-0 flex-col xl:flex-1">
      {/* Welcome header + range selector */}
      <div className="mb-4 flex shrink-0 flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div className="min-w-0">
          <h1 className="truncate text-xl font-semibold text-text">
            Welcome back{firstName ? `, ${firstName}` : ''}
          </h1>
        </div>
        <div className="flex shrink-0 flex-wrap items-center gap-2">
          <FilterDropdown
            label="Filter by domain"
            value={domainId}
            onChange={setDomainId}
            options={[
              { value: null, label: 'All domains' },
              ...(domains ?? []).map((d) => ({ value: d.id, label: d.domain })),
            ]}
          />
          <RangeDropdown range={range} onChange={setRange} days={stats?.days} />
        </div>
      </div>

      {data.account.is_paused && (
        <div className="mb-4 flex shrink-0 items-start gap-3 rounded-xl border border-danger/40 bg-danger-soft p-4">
          <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-danger" />
          <div>
            <div className="text-sm font-semibold text-danger">Account paused</div>
            <div className="text-sm text-danger/90">{data.account.paused_reason}</div>
            <Link to={dash(account, '/health')} className="mt-1 inline-block text-sm font-medium text-danger underline">
              See why and appeal
            </Link>
          </div>
        </div>
      )}

      {data.reputation.total === 0 && <Quickstart />}

      {/* One grid, four cells, so the columns line up row by row: the stat
          tiles sit beside Domain status, the chart beside the Usage +
          Reputation stack. A grid row stretches its cells to equal height,
          which is what pairs them up with no fixed heights anywhere. Row 2 is
          minmax(0,1fr) so it takes the leftover space and the chart shrinks to
          fit instead of pushing the page taller than the viewport.
          Below xl this collapses to one column and just flows. */}
      <div className="grid min-h-0 gap-4 xl:flex-1 xl:grid-cols-[minmax(0,1fr)_320px] xl:grid-rows-[auto_minmax(0,1fr)]">
        {/* Stat tiles - each opens Logs filtered to that status. */}
        <div className="grid grid-cols-2 gap-4 lg:grid-cols-3">
          {statsGate.ready ? (
            [
              {
                status: 'all',
                label: 'Emails sent',
                value: t.sent,
                // All time has no previous period to compare against.
                delta: p ? deltaOf(t.sent, p.sent) : null,
                deltaLabel: 'vs previous period',
              },
              { status: 'delivered', label: 'Delivered', value: t.delivered, sub: `${(t.delivery_rate * 100).toFixed(1)}% delivery rate` },
              {
                status: 'accepted',
                label: 'Accepted',
                // delayed = still in transit, counted with accepted as in the chart.
                value: t.accepted + (t.delayed ?? 0),
                sub: t.delayed > 0 ? `in transit · ${t.delayed.toLocaleString()} delayed` : 'in transit',
              },
              { status: 'bounced', label: 'Bounced', value: t.bounced, sub: `${(t.bounce_rate * 100).toFixed(2)}% bounce rate` },
              { status: 'complained', label: 'Complaints', value: t.complained, sub: `${(t.complaint_rate * 100).toFixed(2)}% complaint rate` },
              { status: 'failed', label: 'Failed', value: t.failed, sub: 'not sent' },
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
            statsGate.showSkeleton && (
              <SkeletonGroup className="col-span-full">
                <SkeletonStatCards count={6} className="grid-cols-2 lg:grid-cols-3" />
              </SkeletonGroup>
            )
          )}
        </div>

        {/* Domain status */}
        <Card className="p-5">
          <div className="mb-3 flex items-center justify-between">
            <h3 className="text-sm font-medium text-text">Domain status</h3>
            <Link to={dash(account, '/domains')} className="text-xs text-accent hover:underline">
              View all
            </Link>
          </div>
          {!domainsGate.ready ? (
            domainsGate.showSkeleton && (
              <SkeletonGroup className="space-y-2.5">
                {[0, 1, 2].map((i) => (
                  <div key={i} className="flex items-center justify-between gap-2">
                    <Skeleton className="h-3.5 w-32" />
                    <Skeleton className="h-6 w-16 rounded-full" />
                  </div>
                ))}
              </SkeletonGroup>
            )
          ) : domains.length === 0 ? (
            <p className="py-4 text-sm text-muted">
              No domains yet.{' '}
              <Link to={dash(account, '/domains')} className="text-accent hover:underline">
                Add one
              </Link>
              .
            </p>
          ) : (
            <ul className="space-y-2.5">
              {domains.slice(0, 4).map((d) => (
                <li key={d.id} className="flex items-center justify-between gap-2">
                  <span className="truncate font-mono text-xs text-text">{d.domain}</span>
                  <StatusPill status={overallDomainPill(d)} />
                </li>
              ))}
            </ul>
          )}
        </Card>

        {/* Email performance chart */}
        <Card className="flex min-h-0 flex-col p-5">
          <div className="mb-1 flex shrink-0 items-center justify-between">
            <h3 className="text-sm font-medium text-text">Email performance</h3>
            <span className="text-xs text-muted">{rangeOf(range).label}</span>
          </div>
          {statsGate.ready ? (
            <LineChart
              fill
              days={stats.days}
              series={chartSeries(stats)}
            />
          ) : (
            statsGate.showSkeleton && (
              <SkeletonGroup>
                <Skeleton className="h-full min-h-[180px] w-full" />
              </SkeletonGroup>
            )
          )}
        </Card>

        {/* Equal halves, together as tall as the chart beside them. */}
        <div className="grid min-h-0 gap-4 xl:grid-rows-2">
          {/* Usage */}
          <Card className="p-5">
            <div className="mb-3 flex items-center justify-between">
              <h3 className="text-sm font-medium text-text">Usage</h3>
              {isCloud && (
                <Link to={dash(account, '/billing')} className="text-xs text-accent hover:underline">
                  View details
                </Link>
              )}
            </div>
            <div className="min-w-0">
              <div className="text-xs text-muted">Emails sent this month</div>
              <div className="mt-1 font-mono text-lg font-semibold text-text">
                {data.quota.month.used.toLocaleString()}
                <span className="font-normal text-muted">
                  {' '}
                  / {data.quota.month.limit.toLocaleString()}
                </span>
              </div>
              <ResetsIn date={data.quota.month.resets_on} />
            </div>
            <div className="mt-4">
              <QuotaBar used={data.quota.day.used} limit={data.quota.day.limit} label="Today" />
            </div>
            {data.voucher && (
              <div className="mt-4 flex items-start gap-2 rounded-lg bg-accent-soft px-3 py-2">
                <Ticket className="mt-0.5 h-3.5 w-3.5 shrink-0 text-accent" />
                {/* Wraps instead of truncating - the rail is ~320px. */}
                <span className="min-w-0 text-xs text-accent">
                  Promo{data.voucher.code && <> <span className="font-mono font-medium">{data.voucher.code}</span></>} active
                  {data.voucher.expires_at ? ` until ${formatDate(data.voucher.expires_at)}` : ' permanently'}
                </span>
              </div>
            )}
          </Card>

          {/* Reputation vs AWS limits (all-time) */}
          <Card className="p-5">
            <div className="mb-3 flex items-center justify-between">
              <h3 className="text-sm font-medium text-text">Reputation</h3>
              <StatusPill status={data.account.is_paused ? 'paused' : 'active'} />
            </div>
            <div className="space-y-3">
              <Gauge
                label="Bounce rate"
                value={data.reputation.bounce_rate}
                limit={data.reputation.bounce_limit}
              />
              <Gauge
                label="Complaint rate"
                value={data.reputation.complaint_rate}
                limit={data.reputation.complaint_limit}
              />
            </div>
            <p className="mt-3 text-xs text-muted">
              {data.reputation.total.toLocaleString()} sends, all time
            </p>
          </Card>
        </div>
      </div>
    </div>
  )
}

// "Resets in N days" from a date-only MYT string; day-diff on dates, never
// timestamps, so browser timezone can't skew it.
function ResetsIn({ date }) {
  if (!date) return null
  const today = new Date()
  const target = new Date(`${date}T00:00:00`)
  const startOfToday = new Date(today.getFullYear(), today.getMonth(), today.getDate())
  const days = Math.max(0, Math.round((target - startOfToday) / 86400000))
  return <div className="mt-0.5 text-xs text-muted">Resets in {days} day{days === 1 ? '' : 's'}</div>
}

// First-run checklist - shown until the first email is sent.
function Quickstart() {
  const { user, account } = useAuth()
  const steps = [
    { n: 1, title: 'Verify a domain', desc: 'Add DNS records so you can send from your address.', to: '/domains' },
    { n: 2, title: 'Create an API key', desc: 'Or generate SMTP credentials for a drop-in setup.', to: '/api-keys' },
    { n: 3, title: 'Send your first email', desc: 'Copy a snippet and fire a test send.', to: '/api-keys' },
  ]
  // Kept deliberately short. This card only appears until the first send, but
  // while it is there it competes with the dashboard for the viewport - the
  // taller it is, the more it squeezes the Usage and Reputation cards. The
  // number sits inline with the title and the description is one line, which
  // is about 90px instead of the 220px a stacked layout costs.
  return (
    <Card className="mb-4 shrink-0 p-4">
      <h3 className="mb-3 text-sm font-semibold text-text">Get started</h3>
      <div className="grid gap-3 sm:grid-cols-3">
        {steps.map((s) => (
          <Link
            key={s.n}
            to={dash(account, s.to)}
            className="flex min-w-0 items-center gap-2.5 rounded-lg border border-border bg-bg px-3 py-2.5 transition-colors hover:border-accent/50"
          >
            <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-accent-soft text-xs font-semibold text-accent">
              {s.n}
            </span>
            <span className="min-w-0">
              <span className="block truncate text-sm font-medium text-text">{s.title}</span>
              <span className="block line-clamp-2 text-xs text-muted sm:line-clamp-1">{s.desc}</span>
            </span>
          </Link>
        ))}
      </div>
    </Card>
  )
}
