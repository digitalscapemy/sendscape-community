import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { ArrowLeft } from 'lucide-react'
import api from '../lib/api'
import { dash } from '../lib/paths'
import { formatDateTime } from '../lib/dates'
import { useAuth } from '../auth/AuthContext'
import { Button, Card, Modal } from '../components/ui'
import StatusPill from '../components/StatusPill'
import LoadError from '../components/LoadError'
import SkeletonGroup, { SkeletonList, SkeletonPageHeader } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import { APPEAL_PILL, RESTRICTION_SOURCE } from '../lib/policies'

const REMEDIATION = {
  removed_bounced: 'Removed every address that bounced',
  removed_complainers: 'Removed everyone who complained or unsubscribed',
  no_purchased_lists: 'Does not use purchased, rented or scraped lists',
  confirmed_opt_in: 'Every recipient opted in',
  double_opt_in: 'Added double opt-in to sign-up forms',
  clear_unsubscribe: 'Clear unsubscribe link in every message',
  identified_sender: 'Sender clearly identifies the business',
  fixed_content: 'Removed the flagged content or links',
  secured_account: 'Secured the account and API keys',
}

const textarea =
  'w-full rounded-lg border border-border bg-bg px-3 py-2 text-sm text-text placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-accent/40'

export default function AppealDetail() {
  const { id } = useParams()
  const { account, user, can } = useAuth()
  const acc = account ?? user
  const [a, setA] = useState(null)
  const [error, setError] = useState(null)
  const [reply, setReply] = useState('')
  const [busy, setBusy] = useState(false)
  const [actionError, setActionError] = useState('')
  const [confirmWithdraw, setConfirmWithdraw] = useState(false)
  const gate = useSkeletonGate(!!a)

  function load() {
    setError(null)
    api.get(`/appeals/${id}`).then((r) => setA(r.data.data)).catch(setError)
  }
  useEffect(load, [id])

  // Poll while it is open, so the operator's question or decision shows up.
  useEffect(() => {
    if (!a || !['pending', 'needs_info'].includes(a.status)) return
    const t = setInterval(() => api.get(`/appeals/${id}`).then((r) => setA(r.data.data)).catch(() => {}), 30000)
    return () => clearInterval(t)
  }, [a, id])

  async function send(e) {
    e.preventDefault()
    setActionError('')
    setBusy(true)
    try {
      const { data } = await api.post(`/appeals/${id}/messages`, { body: reply.trim() })
      setA(data.data)
      setReply('')
    } catch (err) {
      setActionError(err.response?.data?.message || 'Could not send your reply.')
    } finally {
      setBusy(false)
    }
  }

  async function withdraw() {
    setBusy(true)
    try {
      await api.post(`/appeals/${id}/withdraw`)
      setConfirmWithdraw(false)
      load()
    } catch (err) {
      setActionError(err.response?.data?.message || 'Could not withdraw the appeal.')
    } finally {
      setBusy(false)
    }
  }

  if (error && !a) return <LoadError error={error} onRetry={load} backTo={dash(acc, '/appeals')} backLabel="All appeals" />
  if (!gate.ready) {
    return gate.showSkeleton ? (
      <SkeletonGroup>
        <SkeletonPageHeader />
        <SkeletonList />
      </SkeletonGroup>
    ) : null
  }

  const open = ['pending', 'needs_info'].includes(a.status)
  const mayWrite = can('appeals.write') || user?.is_suspended

  return (
    <div className="mx-auto max-w-3xl">
      <Link to={dash(acc, '/appeals')} className="mb-4 inline-flex items-center gap-1.5 text-sm text-muted hover:text-text">
        <ArrowLeft className="h-4 w-4" /> All appeals
      </Link>

      <div className="mb-6 flex flex-wrap items-center gap-3">
        <h1 className="font-mono text-xl font-semibold text-text">{a.reference}</h1>
        <StatusPill status={APPEAL_PILL[a.status] ?? a.status} />
        <span className="text-sm text-muted">Submitted {formatDateTime(a.created_at)}</span>
      </div>

      {a.status === 'needs_info' && (
        <div className="mb-4 rounded-xl border border-accent/40 bg-accent-soft px-4 py-3 text-sm text-accent">
          Our team asked a question below. The review continues once you reply.
        </div>
      )}

      {['approved', 'rejected'].includes(a.status) && (
        <Card className={`mb-4 p-5 ${a.status === 'approved' ? 'border-success/40' : 'border-danger/40'}`}>
          <h2 className={`text-sm font-semibold ${a.status === 'approved' ? 'text-success' : 'text-danger'}`}>
            {a.status === 'approved' ? 'Approved - the restriction was lifted' : 'Not approved - the restriction stays'}
          </h2>
          {a.decision_reason && <p className="mt-1 whitespace-pre-wrap text-sm text-text">{a.decision_reason}</p>}
          {a.probation && (
            <p className="mt-2 text-sm text-warning">
              Probation: daily limit {Number(a.probation.daily_limit).toLocaleString()} for {a.probation.days} days.
            </p>
          )}
          <p className="mt-2 text-xs text-muted">Decided {formatDateTime(a.decided_at)}</p>
        </Card>
      )}

      <Card className="mb-4 space-y-4 p-5">
        {a.restriction && (
          <div>
            <p className="text-xs uppercase tracking-wide text-muted">Appealing</p>
            <p className="mt-1 text-sm text-text">
              {a.restriction.type === 'suspend' ? 'Suspension' : 'Sending pause'} ·{' '}
              {RESTRICTION_SOURCE[a.restriction.source] ?? 'Review'} · since {formatDateTime(a.restriction.started_at)}
            </p>
            <p className="mt-1 text-sm text-muted">{a.restriction.explanation}</p>
          </div>
        )}
        <div>
          <p className="text-xs uppercase tracking-wide text-muted">Your explanation</p>
          <p className="mt-1 whitespace-pre-wrap text-sm text-text">{a.cause}</p>
        </div>
        {a.remediation?.length > 0 && (
          <div>
            <p className="text-xs uppercase tracking-wide text-muted">Steps taken</p>
            <ul className="mt-1 list-disc pl-5 text-sm text-text">
              {a.remediation.map((k) => (
                <li key={k}>{REMEDIATION[k] ?? k}</li>
              ))}
            </ul>
          </div>
        )}
        {a.consent_evidence && (
          <div>
            <p className="text-xs uppercase tracking-wide text-muted">Proof of consent</p>
            <p className="mt-1 whitespace-pre-wrap text-sm text-text">{a.consent_evidence}</p>
          </div>
        )}
      </Card>

      {(a.messages?.length > 0 || open) && (
        <Card className="p-5">
          <h2 className="mb-3 text-sm font-medium text-text">Conversation</h2>
          {a.messages?.length === 0 && <p className="text-sm text-muted">No messages yet.</p>}
          <ul className="space-y-3">
            {a.messages?.map((m) => (
              <li
                key={m.id}
                className={`rounded-xl px-4 py-3 text-sm ${m.from_operator ? 'bg-accent-soft' : 'bg-surface-2'}`}
              >
                <div className="mb-1 flex items-center justify-between gap-2 text-xs text-muted">
                  <span className="font-medium text-text">{m.author}</span>
                  <span>{formatDateTime(m.created_at)}</span>
                </div>
                <p className="whitespace-pre-wrap text-text">{m.body}</p>
              </li>
            ))}
          </ul>

          {open && mayWrite && (
            <form onSubmit={send} className="mt-4 space-y-3">
              {actionError && <div className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{actionError}</div>}
              <textarea
                className={`${textarea} min-h-[90px]`}
                value={reply}
                onChange={(e) => setReply(e.target.value)}
                maxLength={5000}
                placeholder="Add information to your appeal…"
              />
              <div className="flex flex-wrap justify-between gap-2">
                <Button type="button" variant="ghost" onClick={() => setConfirmWithdraw(true)}>
                  Withdraw appeal
                </Button>
                <Button type="submit" disabled={busy || reply.trim().length < 2}>
                  {busy ? 'Sending…' : 'Send'}
                </Button>
              </div>
            </form>
          )}
        </Card>
      )}

      <Modal open={confirmWithdraw} onClose={() => setConfirmWithdraw(false)} title="Withdraw this appeal?">
        <p className="text-sm text-muted">
          The restriction stays in place. A withdrawn appeal does not count towards your appeal limit, and you can submit a new
          one at any time.
        </p>
        <div className="mt-5 flex justify-end gap-2">
          <Button variant="outline" onClick={() => setConfirmWithdraw(false)}>
            Keep it
          </Button>
          <Button variant="danger" onClick={withdraw} disabled={busy}>
            Withdraw
          </Button>
        </div>
      </Modal>
    </div>
  )
}
