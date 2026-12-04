import { useEffect, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { AlertTriangle } from 'lucide-react'
import api from '../lib/api'
import { dash } from '../lib/paths'
import { formatDateTime } from '../lib/dates'
import { useAuth } from '../auth/AuthContext'
import { Button, Card, Checkbox, Field, PageHeader } from '../components/ui'
import LoadError from '../components/LoadError'
import SkeletonGroup, { SkeletonList, SkeletonPageHeader } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import { POLICY_LINKS } from '../lib/policies'

const textarea =
  'w-full rounded-lg border border-border bg-bg px-3 py-2 text-sm text-text placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-accent/40'

// The appeal form. Shows exactly what is being appealed (the same reason,
// numbers and fix steps as the email), then asks what changed.
export default function AppealNew() {
  const { account, user } = useAuth()
  const acc = account ?? user
  const navigate = useNavigate()
  const [params] = useSearchParams()
  const [info, setInfo] = useState(null)
  const [loadError, setLoadError] = useState(null)
  const [cause, setCause] = useState('')
  const [steps, setSteps] = useState([])
  const [evidence, setEvidence] = useState('')
  const [accept, setAccept] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const gate = useSkeletonGate(!!info)

  function load() {
    setLoadError(null)
    const restriction = params.get('restriction')
    api
      .get('/appeals/eligibility', { params: restriction ? { restriction } : {} })
      .then((r) => setInfo(r.data))
      .catch(setLoadError)
  }
  useEffect(load, [params])

  function toggle(key) {
    setSteps((s) => (s.includes(key) ? s.filter((k) => k !== key) : [...s, key]))
  }

  async function submit(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      const { data } = await api.post('/appeals', {
        restriction_id: info.restriction.id,
        cause: cause.trim(),
        remediation: steps,
        consent_evidence: evidence.trim() || null,
        accept_policy: accept,
      })
      navigate(dash(acc, `/appeals/${data.data.id}`))
    } catch (err) {
      const errs = err.response?.data?.errors
      setError((errs && Object.values(errs)[0]?.[0]) || err.response?.data?.message || 'Could not submit the appeal.')
    } finally {
      setBusy(false)
    }
  }

  if (loadError && !info) return <LoadError error={loadError} onRetry={load} />
  if (!gate.ready) {
    return gate.showSkeleton ? (
      <SkeletonGroup>
        <SkeletonPageHeader />
        <SkeletonList />
      </SkeletonGroup>
    ) : null
  }

  const r = info.restriction
  const blocked = !r || info.blocker

  return (
    <div className="mx-auto max-w-3xl">
      <PageHeader title="Submit an appeal" description="Tell us what happened and what you have changed. A person on our Trust & Safety team reviews every appeal." />

      {r && (
        <div className="mb-6 rounded-xl border border-danger/40 bg-danger-soft p-5">
          <div className="flex items-start gap-3">
            <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-danger" />
            <div className="min-w-0">
              <h2 className="text-sm font-semibold text-danger">
                {r.type === 'suspend' ? 'Suspension' : 'Sending pause'} since {formatDateTime(r.started_at)}
              </h2>
              <p className="mt-1 text-sm text-danger/90">{r.explanation}</p>
              {r.reason && <p className="mt-1 text-sm text-danger/80">{r.reason}</p>}
              {r.metrics?.map((m) => (
                <p key={m.label} className="mt-1 font-mono text-xs text-danger">
                  {m.label}: {m.value}
                  {m.limit && ` (limit ${m.limit})`}
                </p>
              ))}
            </div>
          </div>
        </div>
      )}

      {blocked ? (
        <Card className="p-6 text-center">
          <p className="text-sm text-text">{info.blocker?.message}</p>
          <div className="mt-4 flex justify-center gap-2">
            <Link to={dash(acc, '/appeals')}>
              <Button variant="outline">Your appeals</Button>
            </Link>
            <Link to={dash(acc, '/health')}>
              <Button variant="outline">Account health</Button>
            </Link>
          </div>
        </Card>
      ) : (
        <Card className="p-5 sm:p-6">
          {error && <div className="mb-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
          <form onSubmit={submit} className="space-y-6">
            <Field
              label="What happened, and what have you changed?"
              hint="At least 40 characters. Appeals that only ask for sending to be switched back on are not approved."
            >
              <textarea
                className={`${textarea} min-h-[140px]`}
                value={cause}
                onChange={(e) => setCause(e.target.value)}
                maxLength={5000}
                required
                placeholder="For example: we imported a 2019 customer list by mistake. We deleted it, removed every bounced address, and added a confirmation email to our sign-up form."
              />
            </Field>

            <div>
              <p className="mb-2 text-sm font-medium text-text">Which of these have you done?</p>
              {r.fix_steps?.length > 0 && (
                <p className="mb-3 text-xs text-muted">For this restriction we recommend: {r.fix_steps.join(' ')}</p>
              )}
              <div className="grid gap-2 sm:grid-cols-2">
                {info.remediation_options.map((o) => (
                  <Checkbox key={o.key} checked={steps.includes(o.key)} onChange={() => toggle(o.key)} label={o.label} />
                ))}
              </div>
            </div>

            <Field
              label="How did your recipients agree to receive your email?"
              hint="Describe your sign-up form or checkout, with a link if you can. Required in practice for any appeal about bounces or complaints."
            >
              <textarea
                className={`${textarea} min-h-[90px]`}
                value={evidence}
                onChange={(e) => setEvidence(e.target.value)}
                maxLength={5000}
                placeholder="Newsletter sign-up at example.com/join with a confirmation email (double opt-in)."
              />
            </Field>

            <div className="rounded-xl border border-border bg-surface-2/40 px-4 py-3.5">
              <Checkbox
                checked={accept}
                onChange={(e) => setAccept(e.target.checked)}
                required
                label={
                  <>
                    I confirm the above is true and that I will follow the{' '}
                    <Link to={POLICY_LINKS.aup.path} target="_blank" className="text-accent hover:underline">
                      Acceptable Use Policy
                    </Link>{' '}
                    and the{' '}
                    <Link to={POLICY_LINKS.sending.path} target="_blank" className="text-accent hover:underline">
                      Sending Rules
                    </Link>
                    . I understand a further breach can lead to suspension or closure.
                  </>
                }
              />
            </div>

            <p className="text-xs text-muted">
              We aim to reply within {info.rules.target_response_business_days} business days. You can have one appeal
              open at a time; after a rejection you can appeal again after {info.rules.cooldown_days} days (up to{' '}
              {info.rules.max_per_restriction} appeals for this restriction).
            </p>

            <div className="flex justify-end gap-3">
              <Link to={dash(acc, '/health')}>
                <Button type="button" variant="outline">
                  Cancel
                </Button>
              </Link>
              <Button type="submit" disabled={busy || !accept || steps.length === 0 || cause.trim().length < 40}>
                {busy ? 'Submitting…' : 'Submit appeal'}
              </Button>
            </div>
          </form>
        </Card>
      )}
    </div>
  )
}
