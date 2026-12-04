import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import api from '../../lib/api'
import { Card } from '../../components/ui'
import StatusPill from '../../components/StatusPill'
import { formatDateTime } from '../../lib/dates'

const TYPE_LABEL = { pause: 'Pause', suspend: 'Suspension', review: 'Review' }

const VIA_LABEL = {
  appeal: 'Appeal approved',
  operator: 'Lifted by operator',
  automatic: 'Lifted automatically',
  escalated: 'Escalated to a pause',
}

function duration(seconds) {
  if (seconds == null) return '—'
  const m = Math.floor(seconds / 60)
  if (m < 60) return `${Math.max(m, 1)}m`
  const h = Math.floor(m / 60)
  if (h < 48) return `${h}h ${m % 60}m`
  return `${Math.floor(h / 24)}d ${h % 24}h`
}

function Tally({ label, t, children }) {
  return (
    <div className="rounded-lg border border-border p-4">
      <div className="text-xs text-muted">{label}</div>
      <div className="mt-1 text-2xl font-semibold text-text">{t.total}</div>
      <dl className="mt-2 space-y-0.5 text-xs text-muted">{children}</dl>
    </div>
  )
}

function Row({ label, value }) {
  return (
    <div className="flex justify-between gap-2">
      <dt>{label}</dt>
      <dd className="tabular-nums text-text">{value}</dd>
    </div>
  )
}

// Operator report: every pause / suspension / review this account has had,
// how many times each was lifted by an appeal vs an operator, and the rows.
export default function RestrictionHistoryCard({ userId, refreshKey }) {
  const [data, setData] = useState(null)
  const [error, setError] = useState(false)

  useEffect(() => {
    let alive = true
    api
      .get(`/superadmin/users/${userId}/restrictions`)
      .then((r) => alive && (setData(r.data.data), setError(false)))
      .catch(() => alive && setError(true))
    return () => {
      alive = false
    }
  }, [userId, refreshKey])

  const s = data?.summary

  return (
    <Card>
      <div className="flex items-center justify-between border-b border-border px-5 py-3">
        <h3 className="text-sm font-medium text-text">Restriction history</h3>
        <Link to="/superadmin/appeals?status=all" className="text-xs text-accent hover:underline">
          Appeals queue
        </Link>
      </div>
      {error ? (
        <p className="px-5 py-8 text-center text-sm text-muted">Could not load restriction history.</p>
      ) : !data ? (
        <p className="px-5 py-8 text-center text-sm text-muted">Loading...</p>
      ) : (
        <>
          <div className="grid gap-3 p-5 sm:grid-cols-2 lg:grid-cols-4">
            <Tally label="Times paused" t={s.pause}>
              <Row label="Resumed by appeal" value={s.pause.lifted_by_appeal} />
              <Row label="Resumed by superadmin" value={s.pause.lifted_by_operator} />
              <Row label="Resumed automatically" value={s.pause.lifted_automatically} />
              <Row label="Still paused" value={s.pause.open} />
            </Tally>
            <Tally label="Times suspended" t={s.suspend}>
              <Row label="Lifted by appeal" value={s.suspend.lifted_by_appeal} />
              <Row label="Lifted by superadmin" value={s.suspend.lifted_by_operator} />
              <Row label="Still suspended" value={s.suspend.open} />
            </Tally>
            <Tally label="Reviews" t={s.review}>
              <Row label="Recovered on its own" value={s.review.lifted_automatically} />
              <Row label="Closed by superadmin" value={s.review.lifted_by_operator} />
              <Row label="Escalated to pause" value={s.review.escalated} />
              <Row label="Open" value={s.review.open} />
            </Tally>
            <Tally label="Appeals" t={s.appeals}>
              <Row label="Approved" value={s.appeals.approved} />
              <Row label="Rejected" value={s.appeals.rejected} />
              <Row label="Withdrawn" value={s.appeals.withdrawn} />
              <Row label="Open" value={s.appeals.open} />
            </Tally>
          </div>

          {data.items.length === 0 ? (
            <p className="border-t border-border px-5 py-8 text-center text-sm text-muted">
              This account has never been paused, suspended or reviewed.
            </p>
          ) : (
            <div className="overflow-x-auto border-t border-border">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b border-border text-left text-xs text-muted">
                    <th className="px-5 py-2.5 font-medium">Started</th>
                    <th className="px-5 py-2.5 font-medium">Type</th>
                    <th className="px-5 py-2.5 font-medium">How it ended</th>
                    <th className="hidden px-5 py-2.5 font-medium md:table-cell">Duration</th>
                    <th className="hidden px-5 py-2.5 font-medium lg:table-cell">Reason</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border">
                  {data.items.map((r) => (
                    <tr key={r.id} className="align-top">
                      <td className="whitespace-nowrap px-5 py-3 text-xs text-text">
                        {formatDateTime(r.started_at)}
                        <div className="text-muted">{r.source}</div>
                      </td>
                      <td className="px-5 py-3 text-xs text-text">{TYPE_LABEL[r.type] || r.type}</td>
                      <td className="px-5 py-3 text-xs">
                        {r.lifted_via ? (
                          <>
                            <div className="text-text">{VIA_LABEL[r.lifted_via]}</div>
                            <div className="text-muted">
                              {formatDateTime(r.lifted_at)}
                              {r.lifted_by?.name ? ` · ${r.lifted_by.name}` : ''}
                            </div>
                            {r.appeals
                              .filter((a) => a.status === 'approved')
                              .map((a) => (
                                <Link
                                  key={a.id}
                                  to={`/superadmin/appeals/${a.id}`}
                                  className="font-mono text-accent hover:underline"
                                >
                                  {a.reference}
                                </Link>
                              ))}
                          </>
                        ) : (
                          <StatusPill status={r.type === 'review' ? 'pending' : r.type === 'suspend' ? 'suspended' : 'paused'} label="Still open" />
                        )}
                        {r.appeals.length > 0 && (
                          <div className="mt-0.5 text-muted">
                            {r.appeals.length} appeal{r.appeals.length > 1 ? 's' : ''}
                          </div>
                        )}
                      </td>
                      <td className="hidden whitespace-nowrap px-5 py-3 text-xs text-muted md:table-cell">
                        {duration(r.duration_seconds)}
                      </td>
                      <td className="hidden max-w-sm px-5 py-3 lg:table-cell">
                        <span className="line-clamp-2 text-xs text-muted" title={r.reason || ''}>
                          {r.reason || '—'}
                        </span>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </>
      )}
    </Card>
  )
}
