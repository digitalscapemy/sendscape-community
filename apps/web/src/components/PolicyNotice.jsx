import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { FileText } from 'lucide-react'
import api from '../lib/api'
import { useAuth } from '../auth/AuthContext'
import { Button } from './ui'

// Announced policy changes this account has not acknowledged yet
// (GET /policy-notices). It is how an account that turned policy emails off
// still learns of a change, so it stays until someone confirms - there is no
// dismiss-for-now. "I've read them" records the acknowledgement with the
// policy versions, like any other agreement - owners and admins only
// (policies.acknowledge); other members are told to ask one of them.
export default function PolicyNotice() {
  const { can } = useAuth()
  const [notices, setNotices] = useState([])
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    let alive = true
    api
      .get('/policy-notices')
      .then((r) => alive && setNotices(r.data.data ?? []))
      .catch(() => {})
    return () => {
      alive = false
    }
  }, [])

  if (notices.length === 0) return null

  async function acknowledge() {
    setBusy(true)
    try {
      await api.post('/policy-notices/acknowledge')
      setNotices([])
    } finally {
      setBusy(false)
    }
  }

  const summary = notices.find((n) => n.summary)?.summary

  return (
    <div className="mb-6 rounded-lg border border-accent/30 bg-accent-soft/40 px-4 py-3">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div className="flex min-w-0 gap-3">
          <FileText className="mt-0.5 h-4 w-4 shrink-0 text-accent" aria-hidden="true" />
          <div className="min-w-0 text-sm">
            <p className="font-medium text-text">We updated our policies</p>
            <p className="mt-1 text-muted">
              {notices.map((n, i) => (
                <span key={n.key}>
                  {i > 0 && (i === notices.length - 1 ? ' and ' : ', ')}
                  <Link to={n.path} target="_blank" className="text-accent hover:underline">
                    {n.name}
                  </Link>
                </span>
              ))}
              {' '}changed. By continuing to use Sendscape you agree to the updated versions.
            </p>
            {summary && <p className="mt-1.5 whitespace-pre-wrap text-xs text-muted">{summary}</p>}
          </div>
        </div>
        {can('policies.acknowledge') ? (
          <Button size="sm" className="shrink-0" onClick={acknowledge} disabled={busy}>
            {busy ? 'Saving…' : "I've read them"}
          </Button>
        ) : (
          <p className="shrink-0 text-xs text-muted sm:max-w-[14rem] sm:text-right">
            An owner or admin of this account needs to confirm these changes.
          </p>
        )}
      </div>
    </div>
  )
}
