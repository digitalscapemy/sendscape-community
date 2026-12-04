import { Suspense, useCallback, useEffect, useState } from 'react'
import { Link, useParams, useSearchParams } from 'react-router-dom'
import { AlertTriangle, ArrowLeft, Mail, Pause, Play } from 'lucide-react'
import api from '../../lib/api'
import { Button, Card, Field, Input, Modal } from '../../components/ui'
import SkeletonGroup, { SkeletonFormCard, SkeletonPageHeader } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import { formatDate, formatDateTime } from '../../lib/dates'
import StatusPill from '../../components/StatusPill'
import Toggle from '../../components/Toggle'
import CopyableMono from '../../components/CopyableMono'
import { useAuth } from '../../auth/AuthContext'
import { DangerZoneCard, PasswordCard, ProfileCard, SuspendCard } from './UserAccountCards'
import UserDomainsCard from './UserDomainsCard'
import LoadError from '../../components/LoadError'
import TimezoneSelect from '../../components/TimezoneSelect'
import SignupSourceCard from './SignupSourceCard'
import LoginActivityCard from './LoginActivityCard'
import RestrictionHistoryCard from './RestrictionHistoryCard'
import UserHealthSection from './UserHealthSection'
import PauseDetails from './PauseDetails'
import { suspensionCategoryLabel } from '../../lib/suspensionCategories'
import { edition } from '../../edition'

// Tabs are URL-backed (?tab=) so a reload, a shared link or the back button
// lands on the same section.
const TABS = [
  { key: 'overview', label: 'Overview' },
  { key: 'health', label: 'Health' },
  { key: 'billing', label: null }, // edition.userBillingTabLabel
  { key: 'sending', label: 'Domains & API' },
  { key: 'security', label: 'Security & logins' },
  { key: 'actions', label: 'Account actions' },
]

export default function SuperadminUserDetail() {
  const { id } = useParams()
  const { user: me } = useAuth()
  const [params, setParams] = useSearchParams()
  const [data, setData] = useState(null)
  const [loadError, setLoadError] = useState(null)
  const gate = useSkeletonGate(!!data)

  const load = useCallback(() => {
    setLoadError(null)
    api
      .get(`/superadmin/users/${id}`)
      .then((r) => setData(r.data.data))
      // Only the first load gates the page; a failed refresh after an
      // action leaves the loaded data on screen.
      .catch((err) => setLoadError(err))
  }, [id])

  useEffect(() => {
    load()
  }, [load])

  const requested = params.get('tab')
  const tab = TABS.some((t) => t.key === requested) ? requested : 'overview'
  const setTab = (key) => setParams(key === 'overview' ? {} : { tab: key }, { replace: true })

  if (loadError && !data) {
    return <LoadError error={loadError} onRetry={load} backTo="/superadmin/users" backLabel="All users" />
  }

  if (!gate.ready) {
    return !gate.showSkeleton ? null : (
      <SkeletonGroup>
        <SkeletonPageHeader />
        <div className="grid gap-4 md:grid-cols-2">
          <SkeletonFormCard fields={2} />
          <SkeletonFormCard fields={2} />
          <SkeletonFormCard fields={3} />
          <SkeletonFormCard fields={3} />
        </div>
      </SkeletonGroup>
    )
  }

  const { user, quota, reputation } = data
  // Operators (and yourself) cannot be suspended, re-passworded or deleted from
  // here - the backend refuses it too (protected_account).
  const manageable = !user.is_superadmin && user.id !== me?.id
  const restrictionKey = `${user.is_paused}|${user.suspended_at}`

  return (
    <div>
      <Link
        to="/superadmin/users"
        className="mb-3 inline-flex items-center gap-1 text-xs text-muted transition-colors hover:text-text"
      >
        <ArrowLeft className="h-3.5 w-3.5" /> All users
      </Link>

      <UserHeader user={user} review={data.review} manageable={manageable} onChanged={load} />

      {/* Restrictions first: each banner says what is wrong AND carries the
          action that lifts it, so nothing has to be hunted for further down. */}
      <div className="space-y-3">
        {user.suspended_at && <SuspendedBanner user={user} manageable={manageable} onChanged={load} />}
        {user.held_at && !user.suspended_at && <HeldBanner user={user} onApproved={load} />}
        {user.is_paused && <PausedBanner user={user} onChanged={load} />}
        {data.review && !user.is_paused && !user.suspended_at && (
          <ReviewBanner user={user} review={data.review} onDone={load} />
        )}
      </div>

      <KpiStrip user={user} quota={quota} reputation={reputation} />

      <nav
        role="tablist"
        aria-label="User sections"
        className="-mx-1 mt-6 mb-5 flex gap-1.5 overflow-x-auto border-b border-border px-1 pb-2"
      >
        {TABS.map((t) => (t.key === 'billing' ? { ...t, label: edition.userBillingTabLabel } : t)).map((t) => {
          const active = t.key === tab
          const count =
            t.key === 'sending' ? (user.domains_count ?? 0) + (user.api_keys_count ?? 0) : null
          return (
            <button
              key={t.key}
              type="button"
              role="tab"
              aria-selected={active}
              onClick={() => setTab(t.key)}
              className={`flex h-8 shrink-0 items-center gap-1.5 rounded-lg px-3 text-sm whitespace-nowrap transition-colors ${
                active ? 'bg-accent-soft font-medium text-accent' : 'text-muted hover:bg-surface hover:text-text'
              }`}
            >
              {t.label}
              {count > 0 && (
                <span className="rounded-full bg-surface-2 px-1.5 font-mono text-[11px] text-muted">{count}</span>
              )}
            </button>
          )
        })}
      </nav>

      {tab === 'overview' && (
        <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_340px]">
          <div className="flex min-w-0 flex-col gap-4">
            <RecentSendsCard user={user} sends={data.recent_sends} />
            <SignupSourceCard user={user} />
          </div>
          <div className="flex flex-col gap-4">
            <AccountFactsCard user={user} data={data} />
            <DeliverabilityCard data={data} reputation={reputation} />
          </div>
        </div>
      )}

      {tab === 'health' && <UserHealthSection userId={user.id} refreshKey={restrictionKey} />}

      {tab === 'billing' && (() => {
        const Limits = edition.UserLimitsCard ?? LimitsCard
        return (
        <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_360px]">
          <Suspense fallback={<SkeletonFormCard />}>
          <Limits
            key={[
              user.plan, user.daily_limit, user.monthly_limit, user.domain_limit, user.seat_limit, user.webhook_limit,
              user.limits_overridden, user.marketing_plan, user.contact_limit, user.marketing_limits_overridden,
            ].join('|')}
            user={user}
            onSaved={load}
          />
          </Suspense>
          <div className="flex flex-col gap-4">
            {edition.UserBillingCards && (
              <Suspense fallback={null}>
                <edition.UserBillingCards user={user} data={data} onChanged={load} />
              </Suspense>
            )}
            <QuotaTimezoneCard key={`qtz-${user.quota_timezone}`} user={user} onChanged={load} />
          </div>
        </div>
        )
      })()}

      {tab === 'sending' && (
        <div className="grid gap-4 lg:grid-cols-2">
          <UserDomainsCard user={user} onChanged={load} />
          <ApiKeysCard keys={data.api_keys} />
        </div>
      )}

      {tab === 'security' && (
        <div className="flex flex-col gap-4">
          <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            <ProfileCard key={`profile-${user.name}`} user={user} onSaved={load} />
            <EmailVerificationCard user={user} onChanged={load} />
            {manageable && <PasswordCard user={user} />}
          </div>
          <LoginActivityCard userId={user.id} />
          <RestrictionHistoryCard userId={user.id} refreshKey={restrictionKey} />
        </div>
      )}

      {tab === 'actions' && (
        <div className="flex flex-col gap-4">
          <div className="grid gap-4 md:grid-cols-2">
            <KillSwitchCard user={user} onChanged={load} />
            <MessageCard user={user} review={data.review} />
            {manageable && <SuspendCard user={user} onChanged={load} />}
          </div>
          {manageable && <DangerZoneCard user={user} />}
          {!manageable && (
            <p className="text-xs text-muted">
              Suspend, password and delete are hidden: operator accounts (and your own) cannot be changed from here.
            </p>
          )}
        </div>
      )}
    </div>
  )
}

// Identity + the two things an operator reaches for most: stop/resume
// sending and write to the customer. Everything else lives in the tabs.
function UserHeader({ user, review, manageable, onChanged }) {
  const pill = user.suspended_at
    ? <StatusPill status="failed" label="Suspended" />
    : user.held_at
      ? <StatusPill status="pending" label="On hold" />
      : user.is_paused
        ? <StatusPill status="paused" />
        : review
          ? <StatusPill status="pending" label="Under review" />
          : <StatusPill status="active" />

  const meta = [
    `#${user.id}`,
    user.created_at && `Joined ${formatDate(user.created_at)}`,
    user.last_login_at ? `Last sign-in ${formatDateTime(user.last_login_at)}` : 'Never signed in',
    user.country,
  ].filter(Boolean)

  return (
    <Card className="mb-4 p-5">
      <div className="flex flex-col gap-4 md:flex-row md:items-start md:justify-between">
        <div className="flex min-w-0 items-start gap-4">
          <div className="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-accent-soft text-lg font-semibold text-accent">
            {(user.name || user.email || '?').trim().charAt(0).toUpperCase()}
          </div>
          <div className="min-w-0">
            <div className="flex flex-wrap items-center gap-2">
              <h1 className="truncate text-xl font-semibold text-text">{user.name}</h1>
              {pill}
              {!user.email_verified_at && <StatusPill status="pending" label="Unverified email" />}
              {user.is_superadmin && <StatusPill status="approved" label="Operator" />}
            </div>
            <div className="mt-1 text-sm">
              <CopyableMono value={user.email} />
            </div>
            <div className="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-xs text-muted">
              {meta.map((m, i) => (
                <span key={i}>{m}</span>
              ))}
              {user.plan !== undefined && (
                <span>
                  Plan <span className="capitalize text-text">{user.plan}</span>
                </span>
              )}
            </div>
          </div>
        </div>

        <div className="flex shrink-0 flex-wrap gap-2">
          <PauseToggle user={user} onChanged={onChanged} size="sm" />
          {manageable && user.suspended_at && <LiftSuspensionButton user={user} onChanged={onChanged} size="sm" />}
          <MessageButton user={user} review={review} size="sm" />
          <Link to={`/superadmin/emails?user=${user.id}`}>
            <Button size="sm" variant="outline">Sends</Button>
          </Link>
        </div>
      </div>
    </Card>
  )
}

function KpiStrip({ user, quota, reputation }) {
  return (
    <div className="mt-4 grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-5">
      <Kpi
        label="Today"
        value={quota.day.used.toLocaleString()}
        sub={`of ${quota.day.limit.toLocaleString()}`}
        ratio={quota.day.limit ? quota.day.used / quota.day.limit : 0}
      />
      <Kpi
        label="This month"
        value={quota.month.used.toLocaleString()}
        sub={`of ${quota.month.limit.toLocaleString()} · resets ${formatDate(quota.month.resets_on)}`}
        ratio={quota.month.limit ? quota.month.used / quota.month.limit : 0}
      />
      <RateKpi label="Bounce rate" value={reputation.bounce_rate} limit={reputation.bounce_limit} total={reputation.total} />
      <RateKpi
        label="Complaint rate"
        value={reputation.complaint_rate}
        limit={reputation.complaint_limit}
        total={reputation.total}
      />
      {edition.userKpis(user).map((k) => (
        <Kpi key={k.label} {...k} />
      ))}
    </div>
  )
}

function Kpi({ label, value, sub, ratio, tone = 'text-text' }) {
  const bar = ratio == null ? null : ratio >= 1 ? 'bg-danger' : ratio >= 0.8 ? 'bg-warning' : 'bg-accent'
  return (
    <Card className="min-w-0 p-4">
      <div className="text-xs text-muted">{label}</div>
      <div className={`mt-1 truncate font-mono text-xl font-semibold ${tone}`}>{value}</div>
      {sub && <div className="mt-0.5 truncate text-xs text-muted">{sub}</div>}
      {bar && (
        <div className="mt-2 h-1 overflow-hidden rounded-full bg-surface-2">
          <div className={`h-full ${bar}`} style={{ width: `${Math.min(100, ratio * 100)}%` }} />
        </div>
      )}
    </Card>
  )
}

function RateKpi({ label, value, limit, total }) {
  const tone = value > limit ? 'text-danger' : value > limit / 2 ? 'text-warning' : 'text-success'
  return (
    <Kpi
      label={label}
      value={`${(value * 100).toFixed(2)}%`}
      tone={tone}
      sub={`limit ${(limit * 100).toFixed(limit < 0.01 ? 2 : 1)}% · ${total.toLocaleString()} sends`}
    />
  )
}

// Every fact about the account as label / value rows - one place to read,
// instead of sentences scattered across cards.
function AccountFactsCard({ user, data }) {
  const rows = [
    ['User ID', <span key="v" className="font-mono">#{user.id}</span>],
    ['Joined', user.created_at ? formatDateTime(user.created_at) : '—'],
    ['Last sign-in', user.last_login_at ? formatDateTime(user.last_login_at) : 'Never'],
    ['Last sign-in IP', user.last_login_ip ? <CopyableMono key="v" value={user.last_login_ip} /> : '—'],
    ['Signup IP', user.signup_ip ? <CopyableMono key="v" value={user.signup_ip} /> : '—'],
    ['Country', user.country || '—'],
    ['Quota timezone', user.quota_timezone || 'Not set'],
    ['Email verified', user.email_verified_at ? formatDate(user.email_verified_at) : 'No'],
    ...edition.userFacts(user, data, 'plans'),
    ['Contacts', (user.contacts_count ?? 0).toLocaleString()],
    ...edition.userFacts(user, data, 'flags'),
    ['Fast lane', user.fast_lane ? 'On' : 'Off'],
    ...edition.userFacts(user, data, 'extra'),
  ]

  return (
    <Card>
      <h3 className="border-b border-border px-5 py-3 text-sm font-medium text-text">Account</h3>
      <dl className="divide-y divide-border">
        {rows.map(([label, value]) => (
          <div key={label} className="flex items-center justify-between gap-3 px-5 py-2 text-sm">
            <dt className="shrink-0 text-muted">{label}</dt>
            <dd className="min-w-0 truncate text-right text-text">{value}</dd>
          </div>
        ))}
      </dl>
    </Card>
  )
}

function DeliverabilityCard({ data, reputation }) {
  const ses = data.ses_tenant || {}
  const sesStatus = ses.sending_status
  const rows = [
    ['Total sends', reputation.total.toLocaleString()],
    ['SMTP credentials', data.smtp_credentials_count],
    ['Suppressions', data.suppressions_count],
    [
      'SES tenant',
      sesStatus ? (
        <StatusPill key="v"
          status={sesStatus === 'DISABLED' ? 'paused' : 'enabled'}
          label={sesStatus.charAt(0) + sesStatus.slice(1).toLowerCase()}
        />
      ) : ses.configured_at ? (
        'Status unavailable'
      ) : (
        'Not set up'
      ),
    ],
  ]
  if (ses.configured_at) {
    rows.push(['SES suppression', ses.suppression_scope === 'TENANT' ? 'Own list' : 'Shared account list'])
  }

  return (
    <Card>
      <h3 className="border-b border-border px-5 py-3 text-sm font-medium text-text">Deliverability</h3>
      <dl className="divide-y divide-border">
        {rows.map(([label, value]) => (
          <div key={label} className="flex items-center justify-between gap-3 px-5 py-2 text-sm">
            <dt className="shrink-0 text-muted">{label}</dt>
            <dd className="min-w-0 truncate text-right text-text">{value}</dd>
          </div>
        ))}
      </dl>
    </Card>
  )
}

function RecentSendsCard({ user, sends }) {
  return (
    <Card className="min-w-0">
      <div className="flex items-center justify-between border-b border-border px-5 py-3">
        <h3 className="text-sm font-medium text-text">Recent sends</h3>
        <Link to={`/superadmin/emails?user=${user.id}`} className="text-xs text-accent hover:underline">
          View all sends
        </Link>
      </div>
      {sends.length === 0 ? (
        <p className="px-5 py-8 text-center text-sm text-muted">No emails sent yet.</p>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="border-b border-border text-left text-xs text-muted">
                <th className="px-5 py-2 font-medium">Recipient</th>
                <th className="hidden px-3 py-2 font-medium md:table-cell">Subject</th>
                <th className="hidden px-3 py-2 font-medium sm:table-cell">When</th>
                <th className="px-5 py-2 text-right font-medium">Status</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-border">
              {sends.map((s) => (
                <tr key={s.id}>
                  <td className="max-w-[220px] truncate px-5 py-2.5 text-text">{s.to_address}</td>
                  <td className="hidden max-w-[260px] truncate px-3 py-2.5 text-muted md:table-cell">
                    {s.subject || '(no subject)'}
                  </td>
                  <td className="hidden whitespace-nowrap px-3 py-2.5 text-xs text-muted sm:table-cell">
                    {formatDateTime(s.created_at)}
                  </td>
                  <td className="px-5 py-2.5 text-right">
                    <StatusPill status={s.status} />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Card>
  )
}

function ApiKeysCard({ keys }) {
  return (
    <Card>
      <h3 className="border-b border-border px-5 py-3 text-sm font-medium text-text">API keys</h3>
      {keys.length === 0 ? (
        <p className="px-5 py-6 text-center text-sm text-muted">No API keys.</p>
      ) : (
        <ul className="divide-y divide-border">
          {keys.map((k) => (
            <li key={k.id} className="flex items-center justify-between gap-3 px-5 py-3 text-sm">
              <div className="min-w-0">
                <div className="truncate text-text">{k.name}</div>
                <div className="text-xs text-muted">
                  {k.last_used_at ? `Last used ${formatDateTime(k.last_used_at)}` : 'Never used'}
                </div>
              </div>
              <CopyableMono value={`${k.prefix}...`} />
            </li>
          ))}
        </ul>
      )}
    </Card>
  )
}

function SuspendedBanner({ user, manageable, onChanged }) {
  return (
    <div className="flex flex-wrap items-start justify-between gap-3 rounded-xl border border-danger/40 bg-danger-soft p-4">
      <div className="flex min-w-0 items-start gap-3">
        <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-danger" />
        <div className="min-w-0">
          <div className="text-sm font-semibold text-danger">
            Account suspended{user.suspended_at && ` · ${formatDateTime(user.suspended_at)}`}
          </div>
          <div className="text-xs font-medium uppercase tracking-wide text-danger/80">
            {suspensionCategoryLabel(user.suspended_source)}
          </div>
          <div className="break-words text-sm text-danger/90">{user.suspended_reason}</div>
          <Link
            to={`/superadmin/appeals?status=all&q=${encodeURIComponent(user.email)}`}
            className="mt-1 inline-block text-xs text-danger underline"
          >
            Appeals for this account
          </Link>
        </div>
      </div>
      {manageable && <LiftSuspensionButton user={user} onChanged={onChanged} size="sm" />}
    </div>
  )
}

// Why sending stopped, with the Resume button right next to the reason.
function PausedBanner({ user, onChanged }) {
  const [showDetails, setShowDetails] = useState(true)
  return (
    <div className="rounded-xl border border-danger/40 bg-danger-soft p-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="flex min-w-0 flex-1 items-start gap-3">
          <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-danger" />
          <div className="min-w-0">
            <div className="text-sm font-semibold text-danger">Sending paused</div>
            <div className="break-words text-sm text-danger/90">{user.paused_reason}</div>
            <div className="mt-1 flex flex-wrap gap-3 text-xs">
              <button type="button" onClick={() => setShowDetails((v) => !v)} className="text-danger underline">
                {showDetails ? 'Hide details' : 'Show details'}
              </button>
              <Link
                to={`/superadmin/appeals?status=all&q=${encodeURIComponent(user.email)}`}
                className="text-danger underline"
              >
                Appeals for this account
              </Link>
            </div>
          </div>
        </div>
        <PauseToggle user={user} onChanged={onChanged} size="sm" />
      </div>
      {showDetails && (
        <div className="mt-3 border-t border-danger/20 pl-8 pt-1">
          <PauseDetails user={user} />
        </div>
      )}
    </div>
  )
}

function LiftSuspensionButton({ user, onChanged, size = 'md' }) {
  const [busy, setBusy] = useState(false)
  async function lift() {
    if (!window.confirm(`Lift the suspension on ${user.email}? They can sign in and send again.`)) return
    setBusy(true)
    try {
      await api.post(`/superadmin/users/${user.id}/unsuspend`)
      onChanged()
    } finally {
      setBusy(false)
    }
  }
  return (
    <Button size={size} onClick={lift} disabled={busy}>
      {busy ? 'Lifting…' : 'Lift suspension'}
    </Button>
  )
}

export const TRANSACTIONAL_LIMITS = [
  { key: 'daily_limit', label: 'Daily limit', min: 0 },
  { key: 'monthly_limit', label: 'Monthly limit', min: 0 },
  { key: 'domain_limit', label: 'Domain limit', min: 1 },
  { key: 'seat_limit', label: 'Seat limit', min: 1 },
  { key: 'webhook_limit', label: 'Webhook limit', min: 0 },
]

export const MARKETING_LIMITS = [{ key: 'contact_limit', label: 'Contact limit', min: 1 }]

// Remounted by the parent whenever the saved values change, so a reset or a
// plan change always shows what the server stored.
// Approve releases the account and emails its verification code. Rejecting one
// is the Suspend or Delete card further down.
// Over the published limit: sending continues and the operator decides -
// close the review (carry on) or pause. Closing restarts the evidence, so the
// same complaints cannot reopen it.
function ReviewBanner({ user, review, onDone }) {
  const [busy, setBusy] = useState(null)
  const [error, setError] = useState(null)
  const d = review.details || {}

  async function act(kind) {
    setBusy(kind)
    setError(null)
    try {
      if (kind === 'close') await api.post(`/superadmin/users/${user.id}/close-review`)
      else await api.post(`/superadmin/users/${user.id}/pause`, { reason: review.reason || 'Paused after a reputation review.' })
      onDone()
    } catch {
      setError(kind === 'close' ? 'Could not close the review. Try again.' : 'Could not pause this account. Try again.')
    } finally {
      setBusy(null)
    }
  }

  return (
    <div className="rounded-xl border border-warning/40 bg-warning-soft p-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="flex min-w-0 items-start gap-3">
          <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-warning" />
          <div className="min-w-0">
            <div className="text-sm font-semibold text-warning">Under review - sending continues</div>
            <div className="break-words text-sm text-text">{review.reason}</div>
            <div className="mt-1 text-xs text-muted">
              {[
                d.sent != null && `${Number(d.sent).toLocaleString()} sent`,
                d.complaints != null && `${d.complaints} complaint(s)`,
                d.bounces != null && `${d.bounces} hard bounce(s)`,
                d.limit != null && `limit ${d.limit}%`,
                review.started_at && `since ${formatDateTime(review.started_at)}`,
              ]
                .filter(Boolean)
                .join(' · ')}
            </div>
            {error && <div className="mt-1 text-xs text-danger">{error}</div>}
          </div>
        </div>
        <div className="flex shrink-0 gap-2">
          <Button size="sm" variant="secondary" onClick={() => act('close')} disabled={!!busy}>
            {busy === 'close' ? 'Closing…' : 'Close review'}
          </Button>
          <Button size="sm" variant="danger" onClick={() => act('pause')} disabled={!!busy}>
            {busy === 'pause' ? 'Pausing…' : 'Pause sending'}
          </Button>
        </div>
      </div>
    </div>
  )
}

function HeldBanner({ user, onApproved }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)

  async function approve() {
    setBusy(true)
    setError(null)
    try {
      await api.post(`/superadmin/users/${user.id}/approve`)
      onApproved()
    } catch {
      setError('Could not approve this account. Try again.')
      setBusy(false)
    }
  }

  return (
    <div className="flex flex-wrap items-start justify-between gap-3 rounded-xl border border-warning/40 bg-warning-soft p-4">
      <div className="flex min-w-0 items-start gap-3">
        <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-warning" />
        <div className="min-w-0">
          <div className="text-sm font-semibold text-warning">Signup on hold</div>
          <div className="break-words text-sm text-warning/90">{error ?? user.held_reason}</div>
        </div>
      </div>
      <Button size="sm" onClick={approve} disabled={busy}>
        {busy ? 'Approving…' : 'Approve'}
      </Button>
    </div>
  )
}

// Community: the limits alone. Cloud swaps in plans + limits (edition).
function LimitsCard({ user, onSaved }) {
  return (
    <Card className="p-5">
      <h3 className="mb-4 text-sm font-medium text-text">Limits</h3>
      <PlanLimitsForm user={user} onSaved={onSaved} fields={[...TRANSACTIONAL_LIMITS, ...MARKETING_LIMITS]} />
    </Card>
  )
}

// With `plans`, a plan picker that prefills its defaults and an override
// note; without, just the limits.
export function PlanLimitsForm({ user, onSaved, plans = null, planField, fields, overridden, resetField }) {
  const [plan, setPlan] = useState(planField ? user[planField] : null)
  const [values, setValues] = useState(() => Object.fromEntries(fields.map((f) => [f.key, user[f.key] ?? ''])))
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [saved, setSaved] = useState(false)

  // Changing the plan prefills its default limits - still editable, and
  // values that differ from the plan's mark the account as overridden.
  function changePlan(key) {
    setPlan(key)
    const def = plans.find((p) => p.key === key)
    if (def) setValues(Object.fromEntries(fields.map((f) => [f.key, def[f.key] ?? ''])))
  }

  async function submit(body) {
    setError('')
    setBusy(true)
    try {
      await api.patch(`/superadmin/users/${user.id}`, body)
      setSaved(true)
      setTimeout(() => setSaved(false), 1500)
      onSaved()
    } catch (err) {
      const errors = err.response?.data?.errors
      setError((errors && Object.values(errors)[0]?.[0]) || err.response?.data?.message || 'Could not save changes.')
    } finally {
      setBusy(false)
    }
  }

  function save(e) {
    e.preventDefault()
    const limits = Object.fromEntries(fields.map((f) => [f.key, Number(values[f.key])]))
    submit(plans ? { [planField]: plan, ...limits } : limits)
  }

  const current = plans?.find((p) => p.key === plan)

  return (
    <>
      {error && <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      <form onSubmit={save} className="space-y-3">
        {plans && (
        <Field label="Plan" hint="Changing the plan prefills its default limits - adjust below to override.">
          <select
            value={plan}
            onChange={(e) => changePlan(e.target.value)}
            className="h-10 w-full rounded-lg border border-border bg-surface px-3 text-sm text-text focus:border-accent focus:outline-none"
          >
            {/* Keep an unknown/legacy plan selectable so the form never breaks. */}
            {!plans.some((p) => p.key === plan) && <option value={plan}>{plan}</option>}
            {plans.map((p) => (
              <option key={p.key} value={p.key}>
                {p.label}
                {p.archived_at ? ' (archived)' : !p.is_public ? ' (hidden)' : ''}
              </option>
            ))}
          </select>
        </Field>
        )}
        <div className="grid grid-cols-2 gap-3">
          {fields.map((f) => (
            <Field key={f.key} label={f.label}>
              <Input
                type="number"
                min={f.min}
                value={values[f.key]}
                onChange={(e) => setValues((v) => ({ ...v, [f.key]: e.target.value }))}
              />
            </Field>
          ))}
        </div>
        {plans && (
        <div className="flex flex-wrap items-center gap-2 text-xs text-muted">
          {overridden ? (
            <>
              <StatusPill status="pending" label="Overridden" />
              <span>Set by hand - plan edits skip this account.</span>
            </>
          ) : (
            <span>Follows {current?.label || 'the plan'} - plan edits apply automatically.</span>
          )}
        </div>
        )}
        <div className="flex flex-wrap gap-2">
          <Button type="submit" disabled={busy}>
            {saved ? 'Saved' : busy ? 'Saving...' : 'Save changes'}
          </Button>
          {plans && overridden && (
            <Button type="button" variant="outline" disabled={busy} onClick={() => submit({ [resetField]: true })}>
              Reset to plan defaults
            </Button>
          )}
        </div>
      </form>
    </>
  )
}

// Pause / resume sending, used by the header, the paused banner and the
// Account actions tab - one component, so every spot behaves the same.
function PauseToggle({ user, onChanged, size = 'md' }) {
  const [open, setOpen] = useState(false)
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  async function pause(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      await api.post(`/superadmin/users/${user.id}/pause`, { reason })
      setOpen(false)
      setReason('')
      onChanged()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not pause the user.')
    } finally {
      setBusy(false)
    }
  }

  async function unpause() {
    setError('')
    setBusy(true)
    try {
      await api.post(`/superadmin/users/${user.id}/unpause`)
      onChanged()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not resume sending.')
    } finally {
      setBusy(false)
    }
  }

  if (user.is_paused) {
    return (
      <span className="inline-flex flex-col items-end gap-1">
        <Button size={size} onClick={unpause} disabled={busy}>
          <Play className="h-3.5 w-3.5" />
          {busy ? 'Resuming…' : 'Resume sending'}
        </Button>
        {error && <span className="text-xs text-danger">{error}</span>}
      </span>
    )
  }

  return (
    <>
      <Button size={size} variant="danger" onClick={() => setOpen(true)}>
        <Pause className="h-3.5 w-3.5" />
        Pause sending
      </Button>
      <Modal open={open} onClose={() => setOpen(false)} title={`Pause ${user.email}?`}>
        {error && <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
        <form onSubmit={pause} className="space-y-4">
          <Field label="Reason" hint="Shown to the customer on their dashboard.">
            <Input
              value={reason}
              onChange={(e) => setReason(e.target.value)}
              placeholder="e.g. complaint rate spike"
              required
              maxLength={255}
            />
          </Field>
          <div className="flex justify-end gap-2">
            <Button type="button" variant="ghost" onClick={() => setOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" variant="danger" disabled={busy || !reason.trim()}>
              {busy ? 'Pausing...' : 'Pause sending'}
            </Button>
          </div>
        </form>
      </Modal>
    </>
  )
}

function KillSwitchCard({ user, onChanged }) {
  const [busy, setBusy] = useState(false)

  return (
    <Card className="p-5">
      <div className="mb-2 flex items-center justify-between gap-3">
        <h3 className="text-sm font-medium text-text">Sending</h3>
        <StatusPill status={user.is_paused ? 'paused' : 'active'} />
      </div>
      <p className="mb-4 text-sm text-muted">
        Pausing blocks every send instantly - API and SMTP - while leaving dashboard access intact.
      </p>
      <PauseToggle user={user} onChanged={onChanged} />

      {/* Anti-phishing exemption: an authorised agency/partner may use a
          protected brand name in its sender. Content checks still run. */}
      <div className="mt-5 flex items-start justify-between gap-4 border-t border-border pt-4">
        <div>
          <div className="text-sm font-medium text-text">Brand exemption</div>
          <p className="text-xs text-muted">
            Lets this account send as a protected brand (e.g. an authorised Meta partner). Phishing content checks still apply.
          </p>
        </div>
        <Toggle
          checked={!!user.brand_exempt}
          disabled={busy}
          onChange={async (v) => {
            setBusy(true)
            try {
              await api.patch(`/superadmin/users/${user.id}/brand-exempt`, { brand_exempt: v })
              onChanged()
            } finally {
              setBusy(false)
            }
          }}
        />
      </div>

      {/* Fast lane: API/SMTP sends are accepted at once and delivered by the
          fastlane queue workers, paced to the region's SES rate (as bulk, so
          the transactional reserve still protects other customers). */}
      <div className="mt-5 flex items-start justify-between gap-4 border-t border-border pt-4">
        <div>
          <div className="text-sm font-medium text-text">Fast lane</div>
          <p className="text-xs text-muted">
            Sends are accepted instantly and delivered by the fast-lane workers at up to the region&apos;s bulk rate. Only
            turn on while the fastlane worker service is running, or this account&apos;s mail waits as queued.
          </p>
        </div>
        <Toggle
          checked={!!user.fast_lane}
          disabled={busy}
          onChange={async (v) => {
            setBusy(true)
            try {
              await api.patch(`/superadmin/users/${user.id}/fast-lane`, { fast_lane: v })
              onChanged()
            } finally {
              setBusy(false)
            }
          }}
        />
      </div>
    </Card>
  )
}

// A personal email in the operator's own words (a warning before a pause, a
// question). Sent as Sendscape and logged with its full text (admin.message_sent).
function MessageButton({ user, review, size = 'md', variant = 'outline', onSent }) {
  const [open, setOpen] = useState(false)
  const [subject, setSubject] = useState('')
  const [message, setMessage] = useState('')
  const [warning, setWarning] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  function start() {
    setError('')
    if (!subject && !message) {
      setSubject(review ? 'Your sending needs attention' : '')
      setMessage(review ? `We are reviewing your account: ${review.reason}\n\nPlease ` : '')
    }
    setOpen(true)
  }

  async function send(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      await api.post(`/superadmin/users/${user.id}/message`, { subject, message, warning })
      setOpen(false)
      setSubject('')
      setMessage('')
      onSent?.(new Date())
    } catch (err) {
      setError(err.response?.data?.message || 'Could not send the email. Try again.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      <Button size={size} variant={variant} onClick={start}>
        <Mail className="h-3.5 w-3.5" />
        Email customer
      </Button>
      <Modal open={open} onClose={() => setOpen(false)} title={`Email ${user.email}`} size="lg">
        {error && <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
        <form onSubmit={send} className="space-y-4">
          <Field label="Subject">
            <Input value={subject} onChange={(e) => setSubject(e.target.value)} required maxLength={150} />
          </Field>
          <Field label="Message" hint="Plain text. A blank line starts a new paragraph. The customer's name and a link to their account health are added for you.">
            <textarea
              value={message}
              onChange={(e) => setMessage(e.target.value)}
              required
              maxLength={5000}
              rows={9}
              className="w-full rounded-lg border border-border bg-bg px-3 py-2 text-sm text-text placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-accent/40"
            />
          </Field>
          <div className="flex items-center justify-between gap-4">
            <div>
              <div className="text-sm font-medium text-text">Mark as a warning</div>
              <p className="text-xs text-muted">Adds a "Warning from Trust &amp; Safety" label above the subject.</p>
            </div>
            <Toggle checked={warning} onChange={setWarning} />
          </div>
          <div className="flex justify-end gap-2">
            <Button type="button" variant="ghost" onClick={() => setOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" disabled={busy || !subject.trim() || !message.trim()}>
              {busy ? 'Sending…' : 'Send email'}
            </Button>
          </div>
        </form>
      </Modal>
    </>
  )
}

function MessageCard({ user, review }) {
  const [sentAt, setSentAt] = useState(null)
  return (
    <Card className="p-5">
      <h3 className="mb-2 text-sm font-medium text-text">Email this customer</h3>
      <p className="mb-4 text-sm text-muted">
        Send a personal warning or message in your own words to {user.email}. It goes out as Sendscape Trust &amp; Safety
        and is kept in the security log.
      </p>
      <MessageButton user={user} review={review} variant="secondary" onSent={setSentAt} />
      {sentAt && <p className="mt-2 text-xs text-success">Email sent at {formatDateTime(sentAt.toISOString())}.</p>}
    </Card>
  )
}

// Operator bypass for the email-verification gate, which locks the whole
// dashboard until the emailed code is entered. Verifying your OWN account also
// refreshes /auth/me so the gate lifts without a reload.
function EmailVerificationCard({ user, onChanged }) {
  const { user: me, refreshMe } = useAuth()
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const verified = !!user.email_verified_at

  async function verify() {
    if (!window.confirm(`Mark ${user.email} as verified? This unlocks the dashboard for the account without the emailed code.`)) return
    setError('')
    setBusy(true)
    try {
      await api.post(`/superadmin/users/${user.id}/verify-email`)
      if (me?.id === user.id) await refreshMe()
      onChanged()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not verify the address.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card className="p-5">
      <div className="mb-2 flex items-center justify-between gap-3">
        <h3 className="text-sm font-medium text-text">Email verification</h3>
        <StatusPill status={verified ? 'verified' : 'pending'} label={verified ? 'Verified' : 'Unverified'} />
      </div>
      <p className="mb-4 text-sm text-muted">
        {verified
          ? `Verified on ${formatDate(user.email_verified_at)}.`
          : 'Unverified accounts are locked out of the dashboard until they enter the 6-digit code we emailed. Override here if their mailbox never got it.'}
      </p>
      {error && <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      {!verified && (
        <Button variant="secondary" disabled={busy} onClick={verify}>
          {busy ? 'Verifying...' : 'Mark as verified'}
        </Button>
      )}
    </Card>
  )
}

// The zone the account's DAILY quota resets in. Customers set it once (at
// signup or in the required dashboard popup) and cannot change it - this is
// the only way to move it. Today's usage carries over to the new zone's day,
// so a move never refills the daily limit. The customer sees the change in
// their activity feed.
function QuotaTimezoneCard({ user, onChanged }) {
  const [zone, setZone] = useState(user.quota_timezone ?? 'Asia/Kuala_Lumpur')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  async function save() {
    if (!window.confirm(`Move ${user.email}'s daily quota reset to midnight ${zone}?`)) return
    setError('')
    setBusy(true)
    try {
      await api.patch(`/superadmin/users/${user.id}`, { quota_timezone: zone })
      onChanged()
    } catch (err) {
      setError(err.response?.data?.errors?.quota_timezone?.[0] || err.response?.data?.message || 'Could not save the timezone.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card className="p-5">
      <div className="mb-2 flex items-center justify-between gap-3">
        <h3 className="text-sm font-medium text-text">Quota timezone</h3>
        <StatusPill status={user.quota_timezone ? 'active' : 'pending'} label={user.quota_timezone ? 'Locked' : 'Not set'} />
      </div>
      <p className="mb-4 text-sm text-muted">
        {user.quota_timezone
          ? `The daily limit resets at midnight ${user.quota_timezone}${user.country ? ` (country ${user.country})` : ''}. The customer cannot change this; moving it here also sets the country to the zone's own.`
          : 'Not chosen yet - the customer is asked on their next dashboard visit. Until then the daily limit resets at midnight Asia/Kuala_Lumpur.'}
      </p>
      <Field label="Timezone">
        <TimezoneSelect value={zone} onChange={setZone} disabled={busy} />
      </Field>
      {error && <div className="mt-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      <Button className="mt-4" variant="secondary" disabled={busy || zone === user.quota_timezone} onClick={save}>
        {busy ? 'Saving...' : 'Save timezone'}
      </Button>
    </Card>
  )
}

