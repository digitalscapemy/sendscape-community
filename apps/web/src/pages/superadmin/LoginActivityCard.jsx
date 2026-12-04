import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import api from '../../lib/api'
import { Button, Card } from '../../components/ui'
import StatusPill from '../../components/StatusPill'
import { formatDateTime } from '../../lib/dates'

// Operator-only sign-in history (successful + failed) with IPs, read from the
// security_events ledger - so it reaches back 180 days at most.
export default function LoginActivityCard({ userId }) {
  const [page, setPage] = useState(null)
  const [pageNum, setPageNum] = useState(1)
  const [error, setError] = useState(false)

  useEffect(() => {
    let alive = true
    api
      .get(`/superadmin/users/${userId}/logins`, { params: { page: pageNum } })
      .then((r) => alive && (setPage(r.data), setError(false)))
      .catch(() => alive && setError(true))
    return () => {
      alive = false
    }
  }, [userId, pageNum])

  return (
    <Card>
      <div className="flex items-center justify-between border-b border-border px-5 py-3">
        <h3 className="text-sm font-medium text-text">Login activity</h3>
        <span className="text-xs text-muted">Last 180 days</span>
      </div>
      {error ? (
        <p className="px-5 py-8 text-center text-sm text-muted">Could not load login activity.</p>
      ) : !page ? (
        <p className="px-5 py-8 text-center text-sm text-muted">Loading...</p>
      ) : page.data.length === 0 ? (
        <p className="px-5 py-8 text-center text-sm text-muted">No sign-ins recorded.</p>
      ) : (
        <>
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="border-b border-border text-left text-xs text-muted">
                  <th className="px-5 py-2.5 font-medium">When</th>
                  <th className="px-5 py-2.5 font-medium">Result</th>
                  <th className="px-5 py-2.5 font-medium">IP address</th>
                  <th className="hidden px-5 py-2.5 font-medium md:table-cell">Method</th>
                  <th className="hidden px-5 py-2.5 font-medium lg:table-cell">Device</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {page.data.map((e) => (
                  <tr key={e.id}>
                    <td className="whitespace-nowrap px-5 py-3 text-xs text-text">{formatDateTime(e.created_at)}</td>
                    <td className="px-5 py-3">
                      {e.event === 'auth.login' ? (
                        <StatusPill status="active" label="Success" />
                      ) : (
                        <StatusPill status="failed" label="Failed" />
                      )}
                    </td>
                    <td className="px-5 py-3">
                      {e.ip_address ? (
                        <Link
                          to={`/superadmin/users?signup_ip=${encodeURIComponent(e.ip_address)}`}
                          title="Accounts that signed up from this IP"
                          className="font-mono text-xs text-text hover:text-accent hover:underline"
                        >
                          {e.ip_address}
                        </Link>
                      ) : (
                        <span className="text-xs text-muted">—</span>
                      )}
                    </td>
                    <td className="hidden px-5 py-3 text-xs capitalize text-muted md:table-cell">
                      {e.via || 'password'}
                      {e.two_factor ? ' + 2FA' : ''}
                    </td>
                    <td className="hidden max-w-xs px-5 py-3 lg:table-cell">
                      <span className="block truncate text-xs text-muted" title={e.user_agent || ''}>
                        {e.user_agent || '—'}
                      </span>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {page.last_page > 1 && (
            <div className="flex items-center justify-between border-t border-border px-5 py-3 text-xs text-muted">
              <span>
                Page {page.current_page} of {page.last_page} · {page.total} events
              </span>
              <div className="flex gap-2">
                <Button variant="secondary" size="sm" disabled={pageNum <= 1} onClick={() => setPageNum((n) => n - 1)}>
                  Previous
                </Button>
                <Button
                  variant="secondary"
                  size="sm"
                  disabled={pageNum >= page.last_page}
                  onClick={() => setPageNum((n) => n + 1)}
                >
                  Next
                </Button>
              </div>
            </div>
          )}
        </>
      )}
    </Card>
  )
}
