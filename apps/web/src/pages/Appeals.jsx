import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { Scale } from 'lucide-react'
import api from '../lib/api'
import { dash } from '../lib/paths'
import { formatDateTime } from '../lib/dates'
import { useAuth } from '../auth/AuthContext'
import { Button, Card, EmptyState, PageHeader } from '../components/ui'
import StatusPill from '../components/StatusPill'
import LoadError from '../components/LoadError'
import SkeletonGroup, { SkeletonList, SkeletonPageHeader } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import { APPEAL_PILL, POLICY_LINKS, RESTRICTION_SOURCE } from '../lib/policies'

// The account's appeals, newest first, and the way into a new one when the
// account has an open restriction it can still appeal.
export default function Appeals() {
  const { account, user, can } = useAuth()
  const acc = account ?? user
  const [rows, setRows] = useState(null)
  const [eligibility, setEligibility] = useState(null)
  const [error, setError] = useState(null)
  const gate = useSkeletonGate(!!rows)

  function load() {
    setError(null)
    api.get('/appeals').then((r) => setRows(r.data.data)).catch(setError)
    api.get('/appeals/eligibility').then((r) => setEligibility(r.data)).catch(() => setEligibility(null))
  }
  useEffect(load, [])

  if (error && !rows) return <LoadError error={error} onRetry={load} />
  if (!gate.ready) {
    return gate.showSkeleton ? (
      <SkeletonGroup>
        <SkeletonPageHeader />
        <SkeletonList />
      </SkeletonGroup>
    ) : null
  }

  const canAppeal = eligibility?.restriction && !eligibility?.blocker && (can('appeals.write') || user?.is_suspended)

  return (
    <div>
      <PageHeader
        title="Appeals"
        description={
          <>
            Ask for a pause or suspension to be lifted. How appeals are reviewed:{' '}
            <Link to={POLICY_LINKS.enforcement.path} target="_blank" className="text-accent hover:underline">
              Enforcement &amp; Appeals Policy
            </Link>
            .
          </>
        }
        action={
          canAppeal ? (
            <Link to={dash(acc, `/appeals/new?restriction=${eligibility.restriction.id}`)}>
              <Button>Submit an appeal</Button>
            </Link>
          ) : null
        }
      />

      {eligibility?.restriction && eligibility?.blocker && (
        <div className="mb-4 rounded-xl border border-border bg-surface-2/50 px-4 py-3 text-sm text-muted">
          {eligibility.blocker.message}
        </div>
      )}

      {rows.length === 0 ? (
        <EmptyState
          icon={Scale}
          title="No appeals"
          description={
            eligibility?.restriction
              ? 'Your account is restricted. Fix the cause shown on Account health, then submit an appeal.'
              : 'Your account has no active pause or suspension, so there is nothing to appeal.'
          }
          action={
            <Link to={dash(acc, '/health')}>
              <Button variant="outline">Account health</Button>
            </Link>
          }
        />
      ) : (
        <Card className="overflow-hidden">
          <ul className="divide-y divide-border">
            {rows.map((a) => (
              <li key={a.id}>
                <Link
                  to={dash(acc, `/appeals/${a.id}`)}
                  className="flex flex-col gap-1 px-5 py-4 transition-colors hover:bg-surface-2/50 sm:flex-row sm:items-center sm:gap-4"
                >
                  <span className="font-mono text-sm text-text">{a.reference}</span>
                  <span className="min-w-0 flex-1 truncate text-sm text-muted">
                    {a.restriction?.type === 'suspend' ? 'Suspension' : 'Pause'} ·{' '}
                    {RESTRICTION_SOURCE[a.restriction?.source] ?? 'Review'}
                  </span>
                  <span className="text-xs text-muted">{formatDateTime(a.created_at)}</span>
                  <StatusPill status={APPEAL_PILL[a.status] ?? a.status} />
                </Link>
              </li>
            ))}
          </ul>
        </Card>
      )}
    </div>
  )
}
