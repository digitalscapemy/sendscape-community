import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { AlertTriangle, ArrowRight, BookOpen } from 'lucide-react'
import api from '../lib/api'
import { dash } from '../lib/paths'
import { formatDate, formatDateTime } from '../lib/dates'
import { useAuth } from '../auth/AuthContext'
import { Button, Card, PageHeader } from '../components/ui'
import StatusPill from '../components/StatusPill'
import QuotaBar from '../components/QuotaBar'
import SendingControls from '../components/SendingControls'
import LineChart from '../components/charts/LineChart'
import LoadError from '../components/LoadError'
import SkeletonGroup, { SkeletonList, SkeletonPageHeader } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import { APPEAL_PILL, HEALTH_PILL, POLICY_LINKS, RESTRICTION_SOURCE, pct } from '../lib/policies'

// Account health: every metric that can pause this account, how close it is,
// the open restriction (with the appeal button), the restriction history and
// the record of what the account agreed to. Reachable in limited mode while
// the account is suspended.

const TONE = {
  healthy: { bar: 'bg-success', text: 'text-success' },
  warning: { bar: 'bg-warning', text: 'text-warning' },
  at_risk: { bar: 'bg-danger', text: 'text-danger' },
  review: { bar: 'bg-warning', text: 'text-warning' },
  under_review: { bar: 'bg-warning', text: 'text-warning' },
  paused: { bar: 'bg-danger', text: 'text-danger' },
}

// A review is the one restriction that does not stop sending: warning tone,
// no appeal (there is nothing to appeal).
const CALLOUT = {
  danger: {
    box: 'border-danger/40 bg-danger-soft',
    icon: 'text-danger',
    title: 'text-danger',
    body: 'text-danger/90',
    soft: 'text-danger/80',
    faint: 'text-danger/70',
    strong: 'text-danger',
  },
  warning: {
    box: 'border-warning/40 bg-warning-soft',
    icon: 'text-warning',
    title: 'text-warning',
    body: 'text-text',
    soft: 'text-muted',
    faint: 'text-muted',
    strong: 'text-text',
  },
}

const POLICY_NAME = Object.fromEntries(Object.entries(POLICY_LINKS).map(([k, v]) => [k, v.name]))
const CONTEXT = { register: 'Sign-up', domain_add: 'Added a domain', mcp: 'Added a domain (AI assistant)', operator: 'Added by Sendscape support' }

export function MetricCard({ m }) {
  // The bar runs from 0 to 1.25x the limit so "over the limit" is visible.
  const scale = m.limit * 1.25
  const fill = Math.min(100, (m.value / scale) * 100)
  const warnAt = (m.warn_at / scale) * 100
  const limitAt = (m.limit / scale) * 100
  const tone = TONE[m.evaluated ? m.status : 'healthy'] ?? TONE.healthy

  return (
    <Card className="p-5">
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <h3 className="text-sm font-medium text-text">{m.label}</h3>
          <p className="text-xs text-muted">{m.window}</p>
        </div>
        <StatusPill status={m.evaluated ? HEALTH_PILL[m.status] ?? m.status : 'healthy'} />
      </div>

      <div className="mt-3 flex items-baseline gap-2">
        <span className={`font-mono text-2xl font-semibold ${m.evaluated ? tone.text : 'text-muted'}`}>{pct(m.value, 3)}</span>
        <span className="text-xs text-muted">
          {m.count.toLocaleString()} of {m.sample.toLocaleString()} sent
        </span>
      </div>

      <div className="relative mt-3 h-2 w-full rounded-full bg-surface-2" aria-hidden="true">
        <div className={`h-full rounded-full ${tone.bar} transition-[width,background-color] duration-500`} style={{ width: `${fill}%` }} />
        <span className="absolute -top-1 h-4 w-px bg-warning" style={{ left: `${warnAt}%` }} />
        <span className="absolute -top-1 h-4 w-0.5 bg-danger" style={{ left: `${limitAt}%` }} />
      </div>
      <div className="mt-1.5 flex justify-between text-[11px] text-muted">
        <span>Warning {pct(m.warn_at, 3)}</span>
        <span>Review over {pct(m.limit, 3)}</span>
      </div>
      {m.pause_limit != null && (
        <p className="mt-1 text-[11px] text-muted">
          Automatic pause over {pct(m.pause_limit, 3)} on {m.pause_min_sample?.toLocaleString() ?? '1,000'}+ messages
        </p>
      )}

      <p className="mt-3 text-sm text-muted">{m.headroom}</p>
      <Link
        to={`${POLICY_LINKS.sending.path}#${m.docs_anchor}`}
        target="_blank"
        className="mt-2 inline-flex items-center gap-1 text-xs text-accent hover:underline"
      >
        How this is measured <ArrowRight className="h-3 w-3" />
      </Link>
    </Card>
  )
}

// A mild automatic pause (an ordinary rate rule, not phishing or severe) can
// be lifted by the customer once per cooldown after cleaning their list.
function SelfResumeBox({ c, cooldown, onDone }) {
  const [confirmed, setConfirmed] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  async function resume() {
    setBusy(true)
    setError('')
    try {
      await api.post('/health/self-resume', { confirm: true })
      onDone()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not resume sending. Try again.')
      setBusy(false)
    }
  }

  return (
    <div className="mt-4 rounded-lg border border-border bg-surface p-4">
      <p className="text-sm font-medium text-text">Fixed it? Resume sending yourself</p>
      <p className="mt-1 text-sm text-muted">
        You can do this once every {cooldown} days. Only mail sent from now on counts, and if a rate goes over the limit
        again, sending pauses and you will need to appeal.
      </p>
      <label className="mt-3 flex items-start gap-2 text-sm text-text">
        <input type="checkbox" className="mt-0.5" checked={confirmed} onChange={(e) => setConfirmed(e.target.checked)} />
        <span>I removed the addresses that bounced or complained and only email people who asked to hear from me.</span>
      </label>
      {error && <p className={`mt-2 text-sm ${c.body}`}>{error}</p>}
      <div className="mt-3">
        <Button size="sm" onClick={resume} disabled={!confirmed || busy}>
          {busy ? 'Resuming…' : 'Resume sending'}
        </Button>
      </div>
    </div>
  )
}

// Suspended accounts lose their SES identities after a grace period unless an
// appeal is open (backend domains:release-suspended). Tell them the date.
function DomainReleaseNotice({ release, c }) {
  if (!release) return null
  const at = new Date(release.release_at)
  const daysLeft = Math.max(0, Math.ceil((at.getTime() - Date.now()) / 86400000))
  const due = at.getTime() <= Date.now()

  let text
  if (release.pending === 0) {
    text = `Your sending domains were disconnected after ${release.days} days of suspension. If the suspension is lifted, open each domain and click Check status, then update the DKIM records it shows.`
  } else if (release.on_hold) {
    text = `Your appeal is open, so your sending domains stay connected while it is reviewed. If the appeal is not approved, they are disconnected and will need to be set up again with new DNS records.`
  } else if (due) {
    text = `The ${release.days}-day grace period has ended. Your sending domains are being disconnected and will need to be set up again with new DNS records if the suspension is lifted. Submit an appeal now to stop this.`
  } else {
    text = `Submit an appeal by ${formatDate(release.release_at)} (${daysLeft} day${daysLeft === 1 ? '' : 's'} left) to keep your sending domains connected. After that they are disconnected, and if the suspension is lifted later you will need to set them up again with new DNS records.`
  }

  return (
    <div className="mt-4 rounded-lg border border-current/20 bg-surface/60 px-4 py-3">
      <p className={`text-sm font-medium ${c.strong}`}>Sending domains</p>
      <p className={`mt-0.5 text-sm ${c.body}`}>{text}</p>
    </div>
  )
}

function RestrictionCallout({ r, appeal, account, selfResume, domainRelease, canWrite, onChanged }) {
  const suspended = r.type === 'suspend'
  const review = r.type === 'review'
  const c = CALLOUT[review ? 'warning' : 'danger']
  return (
    <div className={`mb-6 rounded-xl border p-5 ${c.box}`}>
      <div className="flex items-start gap-3">
        <AlertTriangle className={`mt-0.5 h-5 w-5 shrink-0 ${c.icon}`} />
        <div className="min-w-0 flex-1">
          <h2 className={`text-base font-semibold ${c.title}`}>
            {suspended ? 'Your account is suspended' : review ? 'Your account is under review' : 'Sending is paused'}
          </h2>
          {review && (
            <p className={`mt-1 text-sm font-medium ${c.strong}`}>
              Sending continues. Fix the rate below - if it keeps climbing, sending may be paused.
            </p>
          )}
          <p className={`mt-1 text-sm ${c.body}`}>{r.explanation}</p>
          {r.reason && <p className={`mt-1 text-sm ${c.soft}`}>{r.reason}</p>}

          {r.metrics?.length > 0 && (
            <dl className="mt-3 grid gap-x-6 gap-y-1 sm:grid-cols-2">
              {r.metrics.map((x) => (
                <div key={x.label} className="flex justify-between gap-3 text-sm">
                  <dt className={c.soft}>{x.label}</dt>
                  <dd className={`font-mono ${c.strong}`}>
                    {x.value}
                    {x.limit && <span className={c.faint}> (limit {x.limit})</span>}
                  </dd>
                </div>
              ))}
            </dl>
          )}

          {r.fix_steps?.length > 0 && (
            <>
              <p className={`mt-4 text-sm font-medium ${c.strong}`}>
                {review ? 'What to fix now' : 'What to fix before you appeal'}
              </p>
              <ul className={`mt-1 list-disc space-y-0.5 pl-5 text-sm ${c.body}`}>
                {r.fix_steps.map((s) => (
                  <li key={s}>{s}</li>
                ))}
              </ul>
            </>
          )}

          <p className={`mt-3 text-xs ${c.faint}`}>Since {formatDateTime(r.started_at)}</p>

          {suspended && <DomainReleaseNotice release={domainRelease} c={c} />}

          {r.type === 'pause' && canWrite && selfResume?.eligible && <SelfResumeBox c={c} cooldown={selfResume.cooldown_days} onDone={onChanged} />}
          {r.type === 'pause' && selfResume?.reason === 'used_recently' && (
            <p className={`mt-3 text-sm ${c.body}`}>
              You already resumed sending yourself once in the last {selfResume.cooldown_days} days, so this pause needs an appeal.
            </p>
          )}

          <div className="mt-4 flex flex-wrap gap-2">
            {appeal && ['pending', 'needs_info'].includes(appeal.status) ? (
              <Link to={dash(account, `/appeals/${appeal.id}`)}>
                <Button size="sm">View appeal {appeal.reference}</Button>
              </Link>
            ) : (
              r.appealable && (
                <Link to={dash(account, `/appeals/new?restriction=${r.id}`)}>
                  <Button size="sm">Submit an appeal</Button>
                </Link>
              )
            )}
            <a href={r.docs_url} target="_blank" rel="noopener">
              <Button size="sm" variant="outline">
                <BookOpen className="h-4 w-4" /> Read the rule
              </Button>
            </a>
          </div>
        </div>
      </div>
    </div>
  )
}

export default function Health() {
  const { account, user, can } = useAuth()
  const [data, setData] = useState(null)
  const [history, setHistory] = useState(null)
  const [accepted, setAccepted] = useState(null)
  const [error, setError] = useState(null)
  const gate = useSkeletonGate(!!data)

  function load() {
    setError(null)
    api.get('/health').then((r) => setData(r.data.data)).catch(setError)
    api.get('/health/restrictions').then((r) => setHistory(r.data.data)).catch(() => setHistory([]))
    api.get('/policy-acceptances').then((r) => setAccepted(r.data.data)).catch(() => setAccepted([]))
  }
  useEffect(load, [])

  if (error && !data) return <LoadError error={error} onRetry={load} />
  if (!gate.ready) {
    return gate.showSkeleton ? (
      <SkeletonGroup>
        <SkeletonPageHeader />
        <SkeletonList />
      </SkeletonGroup>
    ) : null
  }

  const acc = account ?? user
  const windowMetrics = data.metrics.filter((m) => m.key.endsWith('_window'))
  const lifetimeMetrics = data.metrics.filter((m) => m.key.endsWith('_lifetime'))
  const series = data.series ?? []

  return (
    <div>
      <PageHeader
        title="Account health"
        description="Every metric that can put this account under review or pause sending, and how much room you have left."
        action={
          can('appeals.write') || user?.is_suspended ? (
            <Link to={dash(acc, '/appeals')}>
              <Button variant="outline">Appeals</Button>
            </Link>
          ) : null
        }
      />

      {data.restriction && (
        <RestrictionCallout
          r={data.restriction}
          appeal={data.appeal}
          account={acc}
          selfResume={data.self_resume}
          domainRelease={data.domain_release}
          canWrite={can('appeals.write')}
          onChanged={load}
        />
      )}

      <Card className="mb-6 flex flex-col gap-4 p-5 sm:flex-row sm:items-center">
        <div className="min-w-0 flex-1">
          <div className="flex flex-wrap items-center gap-2">
            <StatusPill status={HEALTH_PILL[data.status] ?? data.status} />
            <span className="text-sm text-muted">Health score</span>
            <span className="font-mono text-sm font-semibold text-text">{data.score}/100</span>
          </div>
          <p className="mt-1.5 text-sm text-text">{data.summary}</p>
        </div>
        <Link to={POLICY_LINKS.sending.path} target="_blank" className="shrink-0 text-sm text-accent hover:underline">
          Sending rules
        </Link>
      </Card>

      <h2 className="mb-3 text-sm font-semibold text-text">Last {data.thresholds.window_hours} hours</h2>
      <p className="-mt-2 mb-3 text-xs text-muted">The fastest trigger: a bad send puts the account under review within hours.</p>
      <div className="mb-6 grid gap-4 md:grid-cols-2">
        {windowMetrics.map((m) => (
          <MetricCard key={m.key} m={m} />
        ))}
      </div>

      <h2 className="mb-3 text-sm font-semibold text-text">All time</h2>
      <div className="mb-6 grid gap-4 md:grid-cols-2">
        {lifetimeMetrics.map((m) => (
          <MetricCard key={m.key} m={m} />
        ))}
      </div>

      <div className="mb-6 grid gap-4 lg:grid-cols-[1fr_340px]">
        <Card className="min-w-0 p-5">
          <h3 className="mb-1 text-sm font-medium text-text">Last 7 days</h3>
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
              <p className="mt-0.5 text-xs text-muted">
                {s.window} · {s.note}
              </p>
            </div>
          ))}
          <div className="space-y-3 border-t border-border pt-4">
            <QuotaBar label="Today" used={data.volume.day.used} limit={data.volume.day.limit} />
            <QuotaBar label="This month" used={data.volume.month.used} limit={data.volume.month.limit} />
            {data.volume.probation && (
              <p className="text-xs text-warning">
                Probation: daily limit {data.volume.probation.daily_limit.toLocaleString()} until{' '}
                {formatDate(data.volume.probation.until)}.
              </p>
            )}
          </div>
        </Card>
      </div>

      {!user?.is_suspended && <SendingControls canWrite={can('keys.write')} />}

      <Card className="mb-6 p-5">
        <h3 className="mb-3 text-sm font-medium text-text">Restriction history</h3>
        {history === null ? null : history.length === 0 ? (
          <p className="text-sm text-muted">This account has never been reviewed, paused or suspended.</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[560px] text-left text-sm">
              <thead className="text-xs uppercase tracking-wide text-muted">
                <tr>
                  <th className="py-2 pr-3 font-medium">Type</th>
                  <th className="py-2 pr-3 font-medium">Cause</th>
                  <th className="py-2 pr-3 font-medium">From</th>
                  <th className="py-2 pr-3 font-medium">Lifted</th>
                  <th className="py-2 font-medium">Appeals</th>
                </tr>
              </thead>
              <tbody>
                {history.map((r) => (
                  <tr key={r.id} className="border-t border-border align-top">
                    <td className="py-2 pr-3">
                      <StatusPill
                        status={r.lifted_at ? 'lifted' : r.type === 'suspend' ? 'suspended' : r.type === 'review' ? 'under_review' : 'paused'}
                      />
                      {r.type === 'review' && <div className="mt-1 text-xs text-muted">Review</div>}
                    </td>
                    <td className="py-2 pr-3 text-text">
                      {RESTRICTION_SOURCE[r.source] ?? 'Review'}
                      <div className="text-xs text-muted">{r.explanation}</div>
                    </td>
                    <td className="whitespace-nowrap py-2 pr-3 text-muted">{formatDateTime(r.started_at)}</td>
                    <td className="whitespace-nowrap py-2 pr-3 text-muted">{r.lifted_at ? formatDateTime(r.lifted_at) : '-'}</td>
                    <td className="py-2">
                      {r.appeals.length === 0 ? (
                        <span className="text-muted">-</span>
                      ) : (
                        r.appeals.map((a) => (
                          <Link key={a.id} to={dash(acc, `/appeals/${a.id}`)} className="mr-2 inline-flex items-center gap-1.5">
                            <span className="font-mono text-xs text-accent hover:underline">{a.reference}</span>
                            <StatusPill status={APPEAL_PILL[a.status] ?? a.status} />
                          </Link>
                        ))
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      <Card className="p-5">
        <h3 className="mb-3 text-sm font-medium text-text">What this account agreed to</h3>
        {accepted === null ? null : accepted.length === 0 ? (
          <p className="text-sm text-muted">No agreements recorded yet. They are recorded at sign-up and each time a domain is added.</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[560px] text-left text-sm">
              <thead className="text-xs uppercase tracking-wide text-muted">
                <tr>
                  <th className="py-2 pr-3 font-medium">Policy</th>
                  <th className="py-2 pr-3 font-medium">Version</th>
                  <th className="py-2 pr-3 font-medium">When</th>
                  <th className="py-2 pr-3 font-medium">Context</th>
                  <th className="py-2 font-medium">By / IP</th>
                </tr>
              </thead>
              <tbody>
                {accepted.map((a) => (
                  <tr key={a.id} className="border-t border-border">
                    <td className="py-2 pr-3">
                      <Link to={POLICY_LINKS[a.policy]?.path ?? '/terms'} target="_blank" className="text-accent hover:underline">
                        {POLICY_NAME[a.policy] ?? a.policy}
                      </Link>
                    </td>
                    <td className="py-2 pr-3 font-mono text-xs text-muted">{a.version}</td>
                    <td className="whitespace-nowrap py-2 pr-3 text-muted">{formatDateTime(a.created_at)}</td>
                    <td className="py-2 pr-3 text-muted">
                      {CONTEXT[a.context] ?? a.context}
                      {a.domain && <span className="font-mono text-xs"> · {a.domain}</span>}
                    </td>
                    <td className="py-2 text-muted">
                      {a.actor ?? '-'}
                      {a.ip && <span className="font-mono text-xs"> · {a.ip}</span>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
    </div>
  )
}
