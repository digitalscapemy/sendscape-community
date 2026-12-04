import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { ArrowLeft, ExternalLink } from 'lucide-react'
import api from '../../lib/api'
import { formatDateTime } from '../../lib/dates'
import { Button, Card, Field, Input, Modal } from '../../components/ui'
import StatusPill from '../../components/StatusPill'
import LoadError from '../../components/LoadError'
import SkeletonGroup, { SkeletonList, SkeletonPageHeader } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import { APPEAL_PILL, HEALTH_PILL, pct } from '../../lib/policies'
import { PAUSE_SOURCES } from './PauseDetails'

const REMEDIATION = {
  removed_bounced: 'Removed bounced addresses',
  removed_complainers: 'Removed complainers / unsubscribers',
  no_purchased_lists: 'No purchased / scraped lists',
  confirmed_opt_in: 'All recipients opted in',
  double_opt_in: 'Added double opt-in',
  clear_unsubscribe: 'Clear unsubscribe link',
  identified_sender: 'Sender clearly identified',
  fixed_content: 'Removed flagged content',
  secured_account: 'Secured account / keys',
}

const textarea =
  'w-full rounded-lg border border-border bg-bg px-3 py-2 text-sm text-text placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-accent/40'

function Row({ label, children }) {
  if (children === null || children === undefined || children === '') return null
  return (
    <div className="grid grid-cols-[8.5rem_1fr] gap-2 text-sm">
      <dt className="text-muted">{label}</dt>
      <dd className="min-w-0 break-words text-text">{children}</dd>
    </div>
  )
}

function MetricsTable({ metrics }) {
  return (
    <table className="w-full text-sm">
      <tbody>
        {metrics.map((m) => (
          <tr key={m.key} className="border-t border-border first:border-t-0">
            <td className="py-1.5 pr-2 text-muted">{m.key.replace(/_/g, ' ')}</td>
            <td className="py-1.5 pr-2 text-right font-mono text-text">{pct(m.value, 3)}</td>
            <td className="py-1.5 pr-2 text-right text-xs text-muted">
              {m.count ?? '-'} / {m.sample ?? '-'}
            </td>
            <td className="py-1.5 text-right">
              <StatusPill status={m.evaluated ? HEALTH_PILL[m.status] ?? m.status : 'healthy'} />
            </td>
          </tr>
        ))}
      </tbody>
    </table>
  )
}

// Everything needed to decide one appeal on one screen: the appeal, the
// account it belongs to, its health then and now, its history, what it
// agreed to, and the decision actions.
export default function SuperadminAppealReview() {
  const { id } = useParams()
  const [data, setData] = useState(null)
  const [error, setError] = useState(null)
  const [modal, setModal] = useState(null) // 'approve' | 'reject' | 'info'
  const gate = useSkeletonGate(!!data)

  function load() {
    setError(null)
    api.get(`/superadmin/appeals/${id}`).then((r) => setData(r.data.data)).catch(setError)
  }
  useEffect(load, [id])

  if (error && !data) return <LoadError error={error} onRetry={load} backTo="/superadmin/appeals" backLabel="Appeal queue" />
  if (!gate.ready) {
    return gate.showSkeleton ? (
      <SkeletonGroup>
        <SkeletonPageHeader />
        <SkeletonList />
      </SkeletonGroup>
    ) : null
  }

  const { appeal: a, account: acc, health_now: now } = data
  const open = ['pending', 'needs_info'].includes(a.status)
  const r = a.restriction

  return (
    <div>
      <Link to="/superadmin/appeals" className="mb-4 inline-flex items-center gap-1.5 text-sm text-muted hover:text-text">
        <ArrowLeft className="h-4 w-4" /> Appeal queue
      </Link>

      <div className="mb-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div className="flex flex-wrap items-center gap-3">
          <h1 className="font-mono text-xl font-semibold text-text">{a.reference}</h1>
          <StatusPill status={APPEAL_PILL[a.status] ?? a.status} />
          <span className="text-sm text-muted">Submitted {formatDateTime(a.created_at)}</span>
        </div>
        {open && (
          <div className="flex flex-wrap gap-2">
            <Button variant="outline" onClick={() => setModal('info')}>
              Ask for information
            </Button>
            <Button variant="danger" onClick={() => setModal('reject')}>
              Reject
            </Button>
            <Button onClick={() => setModal('approve')}>Approve &amp; lift</Button>
          </div>
        )}
      </div>

      {!open && (
        <Card className="mb-4 p-4 text-sm">
          <span className="font-medium text-text">Decision:</span>{' '}
          <span className="text-muted">
            {a.status} {a.decided_by && `by ${a.decided_by}`} {a.decided_at && `on ${formatDateTime(a.decided_at)}`}
          </span>
          {a.decision_reason && <p className="mt-1 whitespace-pre-wrap text-text">{a.decision_reason}</p>}
          {a.probation && (
            <p className="mt-1 text-warning">
              Probation {a.probation.daily_limit}/day for {a.probation.days} days
            </p>
          )}
        </Card>
      )}

      <div className="grid gap-4 xl:grid-cols-[1fr_380px]">
        <div className="min-w-0 space-y-4">
          {/* The appeal */}
          <Card className="space-y-4 p-5">
            <div>
              <p className="text-xs uppercase tracking-wide text-muted">Customer explanation</p>
              <p className="mt-1 whitespace-pre-wrap text-sm text-text">{a.cause}</p>
            </div>
            {a.remediation?.length > 0 && (
              <div>
                <p className="text-xs uppercase tracking-wide text-muted">Steps they say they took</p>
                <div className="mt-1 flex flex-wrap gap-1.5">
                  {a.remediation.map((k) => (
                    <span key={k} className="rounded-md bg-surface-2 px-2 py-0.5 text-xs text-text">
                      {REMEDIATION[k] ?? k}
                    </span>
                  ))}
                </div>
              </div>
            )}
            <div>
              <p className="text-xs uppercase tracking-wide text-muted">Proof of consent</p>
              <p className="mt-1 whitespace-pre-wrap text-sm text-text">{a.consent_evidence || <span className="text-muted">None given</span>}</p>
            </div>
            <p className="text-xs text-muted">Submitted by {a.submitted_by ?? 'unknown'}</p>
          </Card>

          {/* The restriction */}
          {r && (
            <Card className="p-5">
              <h2 className="mb-2 text-sm font-medium text-text">What is being appealed</h2>
              <dl className="space-y-1.5">
                <Row label="Type">{r.type === 'suspend' ? 'Suspension' : 'Pause'}</Row>
                <Row label="Rail">{PAUSE_SOURCES[r.source] ?? r.source}</Row>
                <Row label="Reason">{r.reason}</Row>
                <Row label="Since">{formatDateTime(r.started_at)}</Row>
                <Row label="Lifted">{r.lifted_at ? `${formatDateTime(r.lifted_at)} · ${r.lift_reason ?? ''}` : null}</Row>
              </dl>
              {r.details && (
                <pre className="mt-3 max-h-56 overflow-auto rounded-lg bg-surface-2 p-3 text-xs text-text">
                  {JSON.stringify(r.details, null, 2)}
                </pre>
              )}
            </Card>
          )}

          {/* Health then vs now */}
          <div className="grid gap-4 lg:grid-cols-2">
            <Card className="p-5">
              <div className="mb-2 flex items-center justify-between">
                <h2 className="text-sm font-medium text-text">Health at submission</h2>
                {a.health_snapshot && <StatusPill status={HEALTH_PILL[a.health_snapshot.status] ?? a.health_snapshot.status} />}
              </div>
              {a.health_snapshot ? <MetricsTable metrics={a.health_snapshot.metrics} /> : <p className="text-sm text-muted">No snapshot.</p>}
            </Card>
            <Card className="p-5">
              <div className="mb-2 flex items-center justify-between">
                <h2 className="text-sm font-medium text-text">Health now</h2>
                <StatusPill status={HEALTH_PILL[now.status] ?? now.status} />
              </div>
              <MetricsTable metrics={now.metrics} />
              <dl className="mt-3 grid grid-cols-3 gap-3 text-xs">
                {[
                  ['Flags (7d)', now.signals.flagged_content_7d.value],
                  ['Suppressed attempts (7d)', now.signals.suppressed_attempts_7d.value],
                  ['Suppressions', now.signals.suppressions_total.value],
                ].map(([label, value]) => (
                  <div key={label}>
                    <dt className="text-muted">{label}</dt>
                    <dd className="mt-0.5 font-mono text-text">{value}</dd>
                  </div>
                ))}
              </dl>
            </Card>
          </div>

          {/* Conversation */}
          <Card className="p-5">
            <h2 className="mb-3 text-sm font-medium text-text">Conversation</h2>
            {a.messages?.length ? (
              <ul className="space-y-3">
                {a.messages.map((m) => (
                  <li key={m.id} className={`rounded-xl px-4 py-3 text-sm ${m.from_operator ? 'bg-accent-soft' : 'bg-surface-2'}`}>
                    <div className="mb-1 flex justify-between gap-2 text-xs text-muted">
                      <span className="font-medium text-text">{m.from_operator ? `Operator · ${m.author ?? ''}` : m.author}</span>
                      <span>{formatDateTime(m.created_at)}</span>
                    </div>
                    <p className="whitespace-pre-wrap text-text">{m.body}</p>
                  </li>
                ))}
              </ul>
            ) : (
              <p className="text-sm text-muted">No messages.</p>
            )}
          </Card>
        </div>

        <div className="min-w-0 space-y-4">
          {/* Account reference */}
          <Card className="p-5">
            <div className="mb-2 flex items-center justify-between">
              <h2 className="text-sm font-medium text-text">Account</h2>
              <Link to={`/superadmin/users/${acc.id}`} className="inline-flex items-center gap-1 text-xs text-accent hover:underline">
                Open user <ExternalLink className="h-3 w-3" />
              </Link>
            </div>
            <dl className="space-y-1.5">
              <Row label="Reference">
                <span className="font-mono">{acc.reference}</span>
              </Row>
              <Row label="Name">{acc.name}</Row>
              <Row label="Email">{acc.email}</Row>
              <Row label="Plan">{acc.plan}</Row>
              <Row label="Created">{formatDateTime(acc.created_at)}</Row>
              <Row label="Signup">{[acc.signup_ip, acc.signup_country].filter(Boolean).join(' · ') || null}</Row>
              <Row label="State">
                {acc.suspended_at ? 'Suspended' : acc.is_paused ? `Paused (${acc.paused_source ?? '?'})` : 'Active'}
              </Row>
              <Row label="Limits">
                {acc.daily_limit?.toLocaleString()}/day · {acc.monthly_limit?.toLocaleString()}/month
              </Row>
              <Row label="Probation">{acc.probation ? `${acc.probation.daily_limit}/day until ${formatDateTime(acc.probation.until)}` : null}</Row>
              <Row label="Sent (30d)">{acc.sent_30d?.toLocaleString()}</Row>
            </dl>
            {acc.domains?.length > 0 && (
              <div className="mt-3 border-t border-border pt-3">
                <p className="mb-1 text-xs uppercase tracking-wide text-muted">Domains</p>
                <ul className="space-y-1 text-sm">
                  {acc.domains.map((d) => (
                    <li key={d.id} className="flex justify-between gap-2">
                      <span className="truncate font-mono text-xs text-text">{d.domain}</span>
                      <span className="text-xs text-muted">{d.status}</span>
                    </li>
                  ))}
                </ul>
              </div>
            )}
          </Card>

          <Card className="p-5">
            <h2 className="mb-2 text-sm font-medium text-text">Restriction history</h2>
            <ul className="space-y-2 text-sm">
              {data.restrictions.map((x) => (
                <li key={x.id} className="border-t border-border pt-2 first:border-t-0 first:pt-0">
                  <div className="flex justify-between gap-2">
                    <span className="text-text">
                      {x.type} · {PAUSE_SOURCES[x.source] ?? x.source}
                    </span>
                    <StatusPill status={x.lifted_at ? 'lifted' : x.type === 'suspend' ? 'suspended' : 'paused'} />
                  </div>
                  <p className="text-xs text-muted">
                    {formatDateTime(x.started_at)}
                    {x.lifted_at && ` → ${formatDateTime(x.lifted_at)}`}
                  </p>
                  {x.reason && <p className="text-xs text-muted">{x.reason}</p>}
                </li>
              ))}
            </ul>
          </Card>

          <Card className="p-5">
            <h2 className="mb-2 text-sm font-medium text-text">Previous appeals</h2>
            {data.previous_appeals.length === 0 ? (
              <p className="text-sm text-muted">None.</p>
            ) : (
              <ul className="space-y-1.5 text-sm">
                {data.previous_appeals.map((p) => (
                  <li key={p.id} className="flex items-center justify-between gap-2">
                    <Link to={`/superadmin/appeals/${p.id}`} className="font-mono text-xs text-accent hover:underline">
                      {p.reference}
                    </Link>
                    <StatusPill status={APPEAL_PILL[p.status] ?? p.status} />
                  </li>
                ))}
              </ul>
            )}
          </Card>

          <Card className="p-5">
            <h2 className="mb-2 text-sm font-medium text-text">Problem recipient domains (30d)</h2>
            {data.problem_recipient_domains.length === 0 ? (
              <p className="text-sm text-muted">No bounces or complaints.</p>
            ) : (
              <table className="w-full text-sm">
                <thead className="text-xs text-muted">
                  <tr>
                    <th className="pb-1 text-left font-medium">Domain</th>
                    <th className="pb-1 text-right font-medium">Bounces</th>
                    <th className="pb-1 text-right font-medium">Complaints</th>
                  </tr>
                </thead>
                <tbody>
                  {data.problem_recipient_domains.map((d) => (
                    <tr key={d.domain}>
                      <td className="truncate py-0.5 font-mono text-xs text-text">{d.domain}</td>
                      <td className="py-0.5 text-right font-mono text-xs">{d.bounces}</td>
                      <td className="py-0.5 text-right font-mono text-xs">{d.complaints}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </Card>

          <Card className="p-5">
            <h2 className="mb-2 text-sm font-medium text-text">Policy acceptances</h2>
            {data.policy_acceptances.length === 0 ? (
              <p className="text-sm text-muted">None recorded (account predates recording).</p>
            ) : (
              <ul className="max-h-64 space-y-1.5 overflow-y-auto text-xs">
                {data.policy_acceptances.map((p) => (
                  <li key={p.id} className="text-muted">
                    <span className="text-text">{p.policy}</span> v{p.version} · {p.context}
                    {p.domain && ` · ${p.domain}`} · {formatDateTime(p.created_at)} · {p.ip ?? 'no ip'}
                  </li>
                ))}
              </ul>
            )}
          </Card>

          {data.abuse_events.length > 0 && (
            <Card className="p-5">
              <h2 className="mb-2 text-sm font-medium text-text">Abuse events</h2>
              <ul className="space-y-1.5 text-xs">
                {data.abuse_events.map((e, i) => (
                  <li key={i} className="text-muted">
                    <span className="text-text">{e.event}</span> · {formatDateTime(e.created_at)}
                    {e.meta?.kind && ` · ${e.meta.kind}`}
                  </li>
                ))}
              </ul>
              <Link to="/superadmin/anti-phishing" className="mt-2 inline-block text-xs text-accent hover:underline">
                Anti-phishing queue
              </Link>
            </Card>
          )}
        </div>
      </div>

      <DecisionModal kind={modal} appeal={a} onClose={() => setModal(null)} onDone={() => { setModal(null); load() }} />
    </div>
  )
}

function DecisionModal({ kind, appeal, onClose, onDone }) {
  const [text, setText] = useState('')
  const [probation, setProbation] = useState(false)
  const [limit, setLimit] = useState('200')
  const [days, setDays] = useState('14')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    setText('')
    setError('')
    setProbation(false)
  }, [kind])

  if (!kind) return null

  const titles = { approve: `Approve ${appeal.reference}`, reject: `Reject ${appeal.reference}`, info: 'Ask the customer for information' }

  async function submit(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      if (kind === 'approve') {
        await api.post(`/superadmin/appeals/${appeal.id}/approve`, {
          reason: text.trim() || null,
          ...(probation ? { probation: { daily_limit: Number(limit), days: Number(days) } } : {}),
        })
      } else if (kind === 'reject') {
        await api.post(`/superadmin/appeals/${appeal.id}/reject`, { reason: text.trim() })
      } else {
        await api.post(`/superadmin/appeals/${appeal.id}/request-info`, { message: text.trim() })
      }
      onDone()
    } catch (err) {
      const errs = err.response?.data?.errors
      setError((errs && Object.values(errs)[0]?.[0]) || err.response?.data?.message || 'Failed.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open onClose={onClose} title={titles[kind]} size="lg">
      <form onSubmit={submit} className="space-y-4">
        {error && <div className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
        <Field
          label={kind === 'approve' ? 'Note to the customer (optional)' : kind === 'reject' ? 'Reason (sent to the customer)' : 'Question (sent to the customer)'}
          hint={kind === 'reject' ? 'Be specific: what is missing, and what would change the decision.' : undefined}
        >
          <textarea
            className={`${textarea} min-h-[110px]`}
            value={text}
            onChange={(e) => setText(e.target.value)}
            required={kind !== 'approve'}
            maxLength={kind === 'approve' ? 2000 : 5000}
          />
        </Field>

        {kind === 'approve' && (
          <div className="rounded-xl border border-border p-4">
            <label className="flex items-center gap-2 text-sm text-text">
              <input type="checkbox" checked={probation} onChange={(e) => setProbation(e.target.checked)} className="accent-accent" />
              Apply probation (lower daily limit for a while)
            </label>
            {probation && (
              <div className="mt-3 grid grid-cols-2 gap-3">
                <Field label="Daily limit">
                  <Input type="number" min="1" value={limit} onChange={(e) => setLimit(e.target.value)} required />
                </Field>
                <Field label="Days">
                  <Input type="number" min="1" max="90" value={days} onChange={(e) => setDays(e.target.value)} required />
                </Field>
              </div>
            )}
            <p className="mt-2 text-xs text-muted">Approving lifts the restriction immediately and emails the customer.</p>
          </div>
        )}

        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={onClose}>
            Cancel
          </Button>
          <Button type="submit" variant={kind === 'reject' ? 'danger' : 'primary'} disabled={busy}>
            {busy ? 'Saving…' : kind === 'approve' ? 'Approve & lift' : kind === 'reject' ? 'Reject appeal' : 'Send question'}
          </Button>
        </div>
      </form>
    </Modal>
  )
}
