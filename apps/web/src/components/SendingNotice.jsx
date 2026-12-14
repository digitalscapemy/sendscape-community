import { Link } from 'react-router-dom'
import { AlertTriangle, ShieldCheck } from 'lucide-react'
import { useAuth } from '../auth/AuthContext'
import { dash } from '../lib/paths'
import { formatDate, formatDateTimeShort } from '../lib/dates'

// Account-wide sending state on every dashboard page (backend
// PresentsAccount::sendingNotice): a pause - with when it lifts by itself,
// or that it needs an appeal - or a running probation. Suspension has its
// own limited mode, so it never shows here.
export default function SendingNotice() {
  const { account } = useAuth()
  const n = account?.sending_notice
  if (!n) return null

  if (n.type === 'paused') {
    return (
      <div role="alert" className="mb-4 flex shrink-0 items-start gap-3 rounded-xl border border-danger/40 bg-danger-soft p-4">
        <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-danger" aria-hidden="true" />
        <div className="min-w-0 text-sm">
          <div className="font-semibold text-danger">Sending is paused</div>
          {account.paused_reason && <div className="text-danger/90">{account.paused_reason}</div>}
          <div className="text-danger/90">
            {n.resumes_at
              ? `It resumes by itself on ${formatDateTimeShort(n.resumes_at)} if no new spam complaints arrive. Clean your list before then.`
              : n.self_resume
                ? 'You can resume it yourself from Account health once your list is clean.'
                : 'Review the reason and submit an appeal once you have fixed it.'}
          </div>
          <Link to={dash(account, '/health')} className="mt-1 inline-block font-medium text-danger underline">
            See why and what to fix
          </Link>
        </div>
      </div>
    )
  }

  if (n.type === 'probation') {
    return (
      <div className="mb-4 flex shrink-0 items-start gap-3 rounded-xl border border-warning/40 bg-warning-soft p-4">
        <ShieldCheck className="mt-0.5 h-5 w-5 shrink-0 text-warning" aria-hidden="true" />
        <div className="min-w-0 text-sm">
          <div className="font-semibold text-warning">On probation until {formatDate(n.until)}</div>
          <div className="text-text-muted">
            Daily limit {Number(n.daily_limit).toLocaleString()} emails. A complaint rate over 0.08% or a hard-bounce rate
            over 4% pauses sending again straight away.{' '}
            <Link to={dash(account, '/health')} className="font-medium text-accent hover:underline">
              Account health
            </Link>
          </div>
        </div>
      </div>
    )
  }

  return null
}
