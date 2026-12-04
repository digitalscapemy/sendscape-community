import { useEffect, useState } from 'react'
import { ShieldCheck } from 'lucide-react'
import api from '../../lib/api'
import { Card } from '../../components/ui'
import StatusPill from '../../components/StatusPill'
import LineChart from '../../components/charts/LineChart'
import { formatDate, formatDateTime } from '../../lib/dates'
import { HEALTH_PILL, pct } from '../../lib/policies'
import { MetricCard } from '../Health'

const TONE = {
  healthy: { text: 'text-success' },
  warning: { text: 'text-warning' },
  at_risk: { text: 'text-danger' },
  under_review: { text: 'text-warning' },
  paused: { text: 'text-danger' },
}

const RANGES = [7, 30, 90]

// The customer's own Account health page, seen by the operator: live
// metrics against the review / pause limits, signals, and a daily history of
// sends, hard bounces and complaints over 7 / 30 / 90 days.
export default function UserHealthSection({ userId, refreshKey }) {
  const [days, setDays] = useState(30)
  const [data, setData] = useState(null)
  const [error, setError] = useState(false)

  useEffect(() => {
    let alive = true
    api
      .get(`/superadmin/users/${userId}/health`, { params: { days } })
      .then((r) => alive && (setData(r.data.data), setError(false)))
      .catch(() => alive && setError(true))
    return () => {
      alive = false
    }
  }, [userId, days, refreshKey])

  if (error && !data) {
    return (
      <Card className="p-5">
        <p className="text-center text-sm text-muted">Could not load account health.</p>
      </Card>
    )
  }
  if (!data) {
    return (
      <Card className="p-5">
        <p className="text-center text-sm text-muted">Loading account health...</p>
      </Card>
    )
  }

  const windowMetrics = data.metrics.filter((m) => m.key.endsWith('_window'))
  const lifetimeMetrics = data.metrics.filter((m) => m.key.endsWith('_lifetime'))
  const series = data.series ?? []
  const totals = series.reduce(
    (t, d) => ({ sent: t.sent + d.sent, bounces: t.bounces + d.bounces, complaints: t.complaints + d.complaints }),
    { sent: 0, bounces: 0, complaints: 0 },
  )

  return (
    <section>
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h2 className="text-sm font-semibold text-text">Account health</h2>
        <span className="text-xs text-muted">Updated {formatDateTime(data.generated_at)}</span>
      </div>

      <Card className="mb-4 flex flex-col gap-4 p-5 sm:flex-row sm:items-center">
        <div className="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-surface-2">
          <ShieldCheck className={`h-6 w-6 ${TONE[data.status]?.text ?? 'text-danger'}`} />
        </div>
        <div className="min-w-0 flex-1">
          <div className="flex flex-wrap items-center gap-2">
            <StatusPill status={HEALTH_PILL[data.status] ?? data.status} />
            <span className="text-sm text-muted">Health score</span>
            <span className="font-mono text-sm font-semibold text-text">{data.score}/100</span>
          </div>
          <p className="mt-1.5 text-sm text-text">{data.summary}</p>
          {data.volume.probation && (
            <p className="mt-1 text-xs text-warning">
              Probation: daily limit {data.volume.probation.daily_limit.toLocaleString()} until{' '}
              {formatDate(data.volume.probation.until)}.
            </p>
          )}
        </div>
      </Card>

      <h3 className="mb-2 text-xs font-medium uppercase tracking-wide text-muted">
        Last {data.thresholds.window_hours} hours
      </h3>
      <div className="mb-4 grid gap-4 md:grid-cols-2">
        {windowMetrics.map((m) => (
          <MetricCard key={m.key} m={m} />
        ))}
      </div>

      <h3 className="mb-2 text-xs font-medium uppercase tracking-wide text-muted">Since the last lift</h3>
      <div className="mb-4 grid gap-4 md:grid-cols-2">
        {lifetimeMetrics.map((m) => (
          <MetricCard key={m.key} m={m} />
        ))}
      </div>

      <div className="grid gap-4 lg:grid-cols-[1fr_320px]">
        <Card className="min-w-0 p-5">
          <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
            <h3 className="text-sm font-medium text-text">Sending history</h3>
            <div className="flex gap-1" role="group" aria-label="History range">
              {RANGES.map((r) => (
                <button
                  key={r}
                  type="button"
                  onClick={() => setDays(r)}
                  aria-pressed={days === r}
                  className={`rounded-md px-2.5 py-1 text-xs ${
                    days === r ? 'bg-accent text-white' : 'bg-surface-2 text-muted hover:text-text'
                  }`}
                >
                  {r}d
                </button>
              ))}
            </div>
          </div>
          <div className="mb-3 flex flex-wrap gap-x-5 gap-y-1 text-xs text-muted">
            <span>
              Sent <span className="font-mono text-text">{totals.sent.toLocaleString()}</span>
            </span>
            <span>
              Hard bounces <span className="font-mono text-text">{totals.bounces.toLocaleString()}</span>
              {totals.sent > 0 && ` (${pct(totals.bounces / totals.sent, 2)})`}
            </span>
            <span>
              Complaints <span className="font-mono text-text">{totals.complaints.toLocaleString()}</span>
              {totals.sent > 0 && ` (${pct(totals.complaints / totals.sent, 3)})`}
            </span>
          </div>
          {series.length > 0 && (
            <LineChart
              height={220}
              days={series.map((d) => d.date)}
              series={[
                { key: 'sent', label: 'Sent', colorVar: '--chart-accepted', values: series.map((d) => d.sent) },
                { key: 'bounces', label: 'Hard bounces', colorVar: '--chart-bounced', values: series.map((d) => d.bounces) },
                { key: 'complaints', label: 'Complaints', colorVar: '--chart-complained', values: series.map((d) => d.complaints) },
              ]}
            />
          )}
        </Card>

        <Card className="space-y-4 p-5">
          <h3 className="text-sm font-medium text-text">Signals</h3>
          {Object.entries(data.signals).map(([key, s]) => (
            <div key={key}>
              <div className="flex items-baseline justify-between gap-2">
                <span className="text-sm text-muted">{s.label}</span>
                <span className={`font-mono text-sm ${TONE[s.status]?.text ?? 'text-text'}`}>{s.value.toLocaleString()}</span>
              </div>
              <p className="mt-0.5 text-xs text-muted">{s.window}</p>
            </div>
          ))}
        </Card>
      </div>
    </section>
  )
}
