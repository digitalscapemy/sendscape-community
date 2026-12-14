import { Link } from 'react-router-dom'
import { ShieldAlert } from 'lucide-react'
import StatusPill from './StatusPill'
import { formatDate } from '../lib/dates'
import { brandPageLink } from '../lib/brandStatus'
import { Button } from './ui'

// Brand verification state on a domain (backend SendGuard::presentDomain,
// Cloud only - always null in Community, so these render nothing there).
//
// required / needs_info / rejected: mail that uses the brand is held until an
// authorization covers this domain. pending: waiting on an operator.
// authorized: approved until expires_at.

export default function BrandBadge({ domain }) {
  const b = domain?.brand
  if (!b) return null

  const label =
    b.state === 'authorized'
      ? `${b.brand} authorized`
      : b.state === 'pending'
        ? `${b.brand}: review pending`
        : b.state === 'needs_info'
          ? `${b.brand}: needs your reply`
          : b.state === 'rejected'
            ? `${b.brand} not approved`
            : 'Brand verification required'

  return (
    <Link
      to={brandPageLink(domain)}
      onClick={(e) => e.stopPropagation()}
      title={b.state === 'authorized' ? `Verified to use ${b.brand}` : `Mail that uses ${b.brand} is held until verified`}
      className="inline-flex"
    >
      <StatusPill status={`brand_${b.state}`} label={label} />
    </Link>
  )
}

// The detail-page card: what is held and what to do about it.
export function BrandCard({ domain }) {
  const b = domain?.brand
  if (!b) return null

  if (b.state === 'authorized') {
    return (
      <div className="mb-6 rounded-xl border border-success/40 bg-success-soft px-5 py-4 text-sm text-success">
        Verified to use <strong>{b.brand}</strong> on this domain
        {b.expires_at ? ` until ${formatDate(b.expires_at)}` : ''}.
      </div>
    )
  }

  const body = {
    required: `This domain uses the ${b.brand} name${b.kind === 'sender' ? ` in its sender name or address (${b.value})` : ''}. To protect well-known brands from impersonation, mail that uses ${b.brand} is held until you show you work with them. Your account is not paused - everything else keeps sending.`,
    pending: `Your ${b.brand} application is waiting for review. Mail that uses ${b.brand} stays held until it is approved.`,
    needs_info: `We need a little more before we can approve ${b.brand}.`,
    rejected: `Your ${b.brand} application was not approved. Mail that uses ${b.brand} stays held.`,
  }[b.state]

  const action = { required: 'Verify brand', pending: 'View application', needs_info: 'Reply', rejected: 'Apply again' }[b.state]

  return (
    <div className="mb-6 rounded-xl border border-warning/40 bg-warning-soft p-5">
      <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div className="flex min-w-0 items-start gap-3">
          <ShieldAlert className="mt-0.5 h-5 w-5 shrink-0 text-warning" />
          <div className="min-w-0">
            <h2 className="text-sm font-semibold text-text">
              {b.state === 'required' ? 'Brand verification required' : `Brand verification: ${b.brand}`}
            </h2>
            <p className="mt-1 text-sm text-text/80">{body}</p>
            {b.operator_message && (
              <p className="mt-2 rounded-lg bg-bg/60 px-3 py-2 text-sm text-text">
                <span className="font-medium">Note from our team:</span> {b.operator_message}
              </p>
            )}
          </div>
        </div>
        <Link to={brandPageLink(domain)} className="shrink-0">
          <Button size="sm">{action}</Button>
        </Link>
      </div>
    </div>
  )
}
