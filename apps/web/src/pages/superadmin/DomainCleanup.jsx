import { useEffect, useState } from 'react'
import { AlertCircle, CheckCircle2 } from 'lucide-react'
import api from '../../lib/api'
import { Button, Card, Input, PageHeader } from '../../components/ui'
import SkeletonGroup, { SkeletonFormCard } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import LoadError from '../../components/LoadError'

// Domain cleanup: how long an unverified domain may wait before it is removed
// (account + SES), when the warning email goes out, and how long a suspended
// account keeps its SES identities without an appeal. 0 days = sweep off.
// Backend: App\Services\DomainLifecycle, domains:prune-unverified,
// domains:release-suspended (both hourly).

const FIELDS = [
  {
    key: 'unverified_ttl_days',
    title: 'Remove unverified domains after',
    description:
      'Days from adding a domain until it is removed from the account and from SES if it still is not verified. Applies to domains added after you save; existing domains keep the date their owner was already shown. 0 = never remove.',
    max: 'max_days',
  },
  {
    key: 'unverified_warning_days',
    title: 'Warn before removal',
    description: 'The "verify before {date}" email goes out this many days before the removal date. 0 = no warning email.',
    max: 'max_warning_days',
  },
  {
    key: 'suspended_release_days',
    title: 'Disconnect suspended accounts’ domains after',
    description:
      'Days of suspension without an open appeal before the account’s domains (verified ones too) are taken out of SES. The domains stay on the account; if the suspension is lifted the customer sets them up again with new DKIM records. Counted from the suspension date, so a change applies to every suspended account straight away. 0 = never disconnect.',
    max: 'max_days',
  },
]

export default function SuperadminDomainCleanup() {
  const [data, setData] = useState(null)
  const [values, setValues] = useState({})
  const [busy, setBusy] = useState(false)
  const [notice, setNotice] = useState('')
  const [error, setError] = useState('')
  const [loadError, setLoadError] = useState(null)
  const gate = useSkeletonGate(!!data)

  function apply(d) {
    setData(d)
    setValues(Object.fromEntries(FIELDS.map((f) => [f.key, String(d.settings[f.key])])))
  }

  function load() {
    setLoadError(null)
    api.get('/superadmin/domain-cleanup').then((r) => apply(r.data.data)).catch(setLoadError)
  }
  useEffect(load, [])

  async function save(patch) {
    setBusy(true)
    setError('')
    setNotice('')
    try {
      const { data: res } = await api.patch('/superadmin/domain-cleanup', patch)
      apply(res.data)
      setNotice('Saved. The hourly cleanup uses the new periods from its next run.')
    } catch (err) {
      const errors = err.response?.data?.errors
      setError((errors && Object.values(errors)[0]?.[0]) || err.response?.data?.message || 'Could not save. Please try again.')
    }
    setBusy(false)
  }

  const dirty = data && FIELDS.some((f) => Number(values[f.key]) !== data.settings[f.key])
  const invalid = FIELDS.some((f) => values[f.key] === '' || Number.isNaN(Number(values[f.key])))

  function submit(e) {
    e.preventDefault()
    save(Object.fromEntries(FIELDS.map((f) => [f.key, Number(values[f.key])])))
  }

  return (
    <div>
      <PageHeader
        title="Domain cleanup"
        description="Automatic removal of domains that never verify, and release of SES identities held by suspended accounts. Both run every hour."
      />

      {loadError && !data ? (
        <LoadError error={loadError} onRetry={load} />
      ) : !gate.ready ? (
        gate.showSkeleton && (
          <SkeletonGroup>
            <SkeletonFormCard />
          </SkeletonGroup>
        )
      ) : (
        <div className="space-y-4">
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <Stat label="Unverified, removal scheduled" value={data.stats.unverified_scheduled} />
            <Stat label="Removed within 7 days" value={data.stats.unverified_due_7d} />
            <Stat
              label="Suspended, still in SES"
              value={data.stats.suspended_pending}
              hint={data.stats.suspended_on_hold ? `${data.stats.suspended_on_hold} held by an open appeal` : null}
            />
            <Stat label="Released from SES" value={data.stats.suspended_released} />
          </div>

          <Card className="p-5">
            <form onSubmit={submit} className="space-y-5">
              {FIELDS.map((f) => {
                const def = data.defaults[f.key]
                const saved = data.settings[f.key]
                return (
                  <div key={f.key} className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between sm:gap-6">
                    <div className="min-w-0">
                      <div className="text-sm font-medium text-text">{f.title}</div>
                      <p className="mt-0.5 text-sm text-muted">{f.description}</p>
                      <p className="mt-1 text-xs text-muted">
                        Default {def} days
                        {saved !== def && (
                          <>
                            {' · '}
                            <button
                              type="button"
                              className="text-accent hover:underline disabled:opacity-50"
                              disabled={busy}
                              onClick={() => save({ reset: [f.key] })}
                            >
                              Reset to default
                            </button>
                          </>
                        )}
                      </p>
                    </div>
                    <div className="relative w-32 shrink-0">
                      <Input
                        type="number"
                        min={0}
                        max={data.limits[f.max]}
                        value={values[f.key]}
                        onChange={(e) => setValues({ ...values, [f.key]: e.target.value })}
                        className="pr-12"
                        aria-label={f.title}
                      />
                      <span className="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-muted">days</span>
                    </div>
                  </div>
                )
              })}

              {error && (
                <p className="flex items-center gap-1.5 text-sm text-danger">
                  <AlertCircle className="h-4 w-4 shrink-0" /> {error}
                </p>
              )}
              {notice && (
                <p className="flex items-center gap-1.5 text-sm text-success">
                  <CheckCircle2 className="h-4 w-4 shrink-0" /> {notice}
                </p>
              )}

              <div className="flex justify-end gap-2">
                <Button type="button" variant="outline" disabled={!dirty || busy} onClick={() => apply(data)}>
                  Discard
                </Button>
                <Button type="submit" disabled={!dirty || invalid || busy}>
                  {busy ? 'Saving…' : 'Save'}
                </Button>
              </div>
            </form>
          </Card>
        </div>
      )}
    </div>
  )
}

function Stat({ label, value, hint }) {
  return (
    <Card className="p-4">
      <div className="text-xs text-muted">{label}</div>
      <div className="mt-1 text-xl font-semibold text-text">{Number(value).toLocaleString()}</div>
      {hint && <div className="mt-0.5 text-xs text-muted">{hint}</div>}
    </Card>
  )
}
