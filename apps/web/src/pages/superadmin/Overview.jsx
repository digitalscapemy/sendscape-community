import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import api from '../../lib/api'
import { Card, PageHeader } from '../../components/ui'
import SkeletonGroup, { SkeletonList, SkeletonPageHeader, SkeletonStatCards } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import StatusPill from '../../components/StatusPill'
import { sendStatusMeta } from '../../lib/sendStatus'

export default function SuperadminOverview() {
  const [data, setData] = useState(null)
  const [health, setHealth] = useState(null)
  const gate = useSkeletonGate(!!data)

  useEffect(() => {
    api.get('/superadmin/stats').then((r) => setData(r.data.data))
    api.get('/superadmin/delivery-health').then((r) => setHealth(r.data.data)).catch(() => setHealth({ rows: [], alerting: [] }))
  }, [])

  if (!gate.ready) {
    return !gate.showSkeleton ? null : (
      <SkeletonGroup>
        <SkeletonPageHeader />
        <div className="space-y-4">
          <SkeletonStatCards count={4} />
          <SkeletonList rows={5} />
        </div>
      </SkeletonGroup>
    )
  }

  return (
    <div>
      <PageHeader title="Platform overview" description="Every customer shares one SES account - this is its health" />

      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <Stat label="Users" value={data.users.total} sub={`${data.users.paused} paused · ${data.users.new_this_week} new this week`} />
        <Stat label="Domains" value={data.domains.total} sub={`${data.domains.verified} verified`} />
        <Stat label="Sends today" value={data.sends.today} sub={`${data.sends.total.toLocaleString()} all time`} />
        <Card className="p-5">
          <div className="text-sm text-muted">Reputation</div>
          <div className="mt-2 space-y-1.5">
            <Rate label="Bounce" value={data.health.bounce_rate} limit={data.health.bounce_limit} />
            <Rate label="Complaint" value={data.health.complaint_rate} limit={data.health.complaint_limit} />
          </div>
        </Card>
      </div>

      <Card className="mt-4">
        <div className="border-b border-border px-5 py-3">
          <h3 className="text-sm font-medium text-text">Delivery health (24h)</h3>
          <p className="mt-0.5 text-xs text-muted">
            Sends still Accepted hours later mean an identity with no feedback channel. Hosts over threshold are also warned to Slack hourly.
          </p>
        </div>
        {!health ? (
          <p className="px-5 py-6 text-center text-sm text-muted">Loading…</p>
        ) : health.rows.length === 0 ? (
          <p className="px-5 py-6 text-center text-sm text-muted">No sends in the last 24 hours.</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="border-b border-border text-left text-xs text-muted">
                  <th className="px-5 py-2.5 font-medium">Sending host</th>
                  <th className="px-5 py-2.5 text-right font-medium">Sent</th>
                  <th className="px-5 py-2.5 text-right font-medium">Delivered</th>
                  <th className="px-5 py-2.5 text-right font-medium">Stuck</th>
                  <th className="px-5 py-2.5 text-right font-medium">Bounced</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {health.rows.slice(0, 8).map((r) => {
                  const bad = health.alerting.includes(r.host)
                  return (
                    <tr key={r.host} className={bad ? 'text-danger' : 'text-text'}>
                      <td className="px-5 py-2.5 font-mono text-xs">{r.host}</td>
                      <td className="px-5 py-2.5 text-right font-mono text-xs">{r.total.toLocaleString()}</td>
                      <td className="px-5 py-2.5 text-right font-mono text-xs">{r.delivered.toLocaleString()}</td>
                      <td className="px-5 py-2.5 text-right font-mono text-xs">
                        {r.stuck.toLocaleString()} ({Math.round(r.stuck_share * 100)}%)
                      </td>
                      <td className="px-5 py-2.5 text-right font-mono text-xs">{r.bounced.toLocaleString()}</td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      <Card className="mt-4">
        <div className="flex items-center justify-between border-b border-border px-5 py-3">
          <h3 className="text-sm font-medium text-text">Recent sends</h3>
          <Link to="/superadmin/emails" className="text-xs text-accent hover:underline">
            View all
          </Link>
        </div>
        {data.recent_sends.length === 0 ? (
          <p className="px-5 py-8 text-center text-sm text-muted">No emails sent yet.</p>
        ) : (
          <ul className="divide-y divide-border">
            {data.recent_sends.map((s) => {
              const { Icon, cls } = sendStatusMeta(s.status)
              return (
                <li key={s.id} className="flex items-center justify-between gap-3 px-5 py-3 text-sm">
                  <div className="flex min-w-0 items-center gap-2.5">
                    <span className={`flex h-6 w-6 shrink-0 items-center justify-center rounded-lg ${cls}`}>
                      <Icon className="h-3 w-3" />
                    </span>
                    <div className="min-w-0">
                      <div className="truncate text-text">{s.to_address}</div>
                      <div className="truncate text-xs text-muted">
                        {s.user?.email} · {s.subject || '(no subject)'}
                      </div>
                    </div>
                  </div>
                  <StatusPill status={s.status} />
                </li>
              )
            })}
          </ul>
        )}
      </Card>
    </div>
  )
}

function Stat({ label, value, sub }) {
  return (
    <Card className="p-5">
      <div className="text-sm text-muted">{label}</div>
      <div className="mt-1 text-2xl font-semibold text-text">{value.toLocaleString()}</div>
      {sub && <div className="mt-1 text-xs text-muted">{sub}</div>}
    </Card>
  )
}

// Rate colored against the AWS threshold: danger when over, warning past half.
function Rate({ label, value, limit }) {
  const tone = value > limit ? 'text-danger' : value > limit / 2 ? 'text-warning' : 'text-success'
  return (
    <div className="flex items-baseline justify-between">
      <span className="text-sm text-muted">{label}</span>
      <span className={`font-mono text-sm ${tone}`}>{(value * 100).toFixed(2)}%</span>
    </div>
  )
}
