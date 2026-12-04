import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import api from '../../lib/api'
import { formatDateTime } from '../../lib/dates'
import { Button, Card, Field, Modal, PageHeader, Select } from '../../components/ui'
import StatusPill from '../../components/StatusPill'
import LoadError from '../../components/LoadError'
import SkeletonGroup, { SkeletonList, SkeletonPageHeader } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'

// Policies in force (versions live in backend config/policies.php), how many
// accounts accepted each current version, and the "email every customer that
// a policy changed" button - with the recipient count confirmed first.
export default function SuperadminPolicies() {
  const [data, setData] = useState(null)
  const [error, setError] = useState(null)
  const [announcing, setAnnouncing] = useState(null)
  const gate = useSkeletonGate(!!data)

  function load() {
    setError(null)
    api.get('/superadmin/policies').then((r) => setData(r.data)).catch(setError)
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

  return (
    <div>
      <PageHeader
        title="Policies"
        description="Announce a new version after bumping it in backend config/policies.php and deploying."
        action={<Button onClick={() => setAnnouncing(data.policies[0]?.key)}>Announce an update</Button>}
      />

      <Card className="mb-6 overflow-hidden">
        <table className="w-full text-sm">
          <thead className="border-b border-border text-left text-xs text-muted">
            <tr>
              <th className="px-5 py-2.5 font-medium">Policy</th>
              <th className="px-5 py-2.5 font-medium">Version</th>
              <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Accounts accepted this version</th>
              <th className="px-5 py-2.5 font-medium">Announced</th>
              <th className="px-5 py-2.5" />
            </tr>
          </thead>
          <tbody className="divide-y divide-border">
            {data.policies.map((p) => (
              <tr key={p.key}>
                <td className="px-5 py-3">
                  <Link to={p.path} target="_blank" className="text-accent hover:underline">
                    {p.name}
                  </Link>
                </td>
                <td className="px-5 py-3 font-mono text-xs text-muted">{p.version}</td>
                <td className="hidden px-5 py-3 font-mono text-text sm:table-cell">{p.accepted_accounts.toLocaleString()}</td>
                <td className="px-5 py-3">
                  <StatusPill status={p.announced ? 'announced' : 'not_announced'} />
                </td>
                <td className="px-5 py-3 text-right">
                  <Button size="sm" variant="ghost" onClick={() => setAnnouncing(p.key)}>
                    Announce
                  </Button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </Card>

      <h2 className="mb-3 text-sm font-semibold text-text">Announcement history</h2>
      <Card className="overflow-hidden">
        {data.announcements.length === 0 ? (
          <p className="px-5 py-4 text-sm text-muted">No policy updates have been announced yet.</p>
        ) : (
          <ul className="divide-y divide-border">
            {data.announcements.map((a) => (
              <li key={a.id} className="px-5 py-3 text-sm">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <span className="text-text">
                    {a.policy} <span className="font-mono text-xs text-muted">v{a.version}</span>
                  </span>
                  <span className="text-xs text-muted">
                    {a.recipients.toLocaleString()} recipients · {a.sent_at ? formatDateTime(a.sent_at) : 'not sent'}
                    {a.sent_by && ` · ${a.sent_by}`}
                  </span>
                </div>
                <p className="mt-1 whitespace-pre-wrap text-xs text-muted">{a.summary}</p>
              </li>
            ))}
          </ul>
        )}
      </Card>

      <AnnounceModal
        policyKey={announcing}
        policies={data.policies}
        recipients={data.recipient_count}
        onClose={() => setAnnouncing(null)}
        onDone={() => {
          setAnnouncing(null)
          load()
        }}
      />
    </div>
  )
}

function AnnounceModal({ policyKey, policies, recipients, onClose, onDone }) {
  const [policy, setPolicy] = useState(policyKey)
  const [summary, setSummary] = useState('')
  const [confirm, setConfirm] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [result, setResult] = useState(null)

  useEffect(() => {
    setPolicy(policyKey)
    setSummary('')
    setConfirm(false)
    setError('')
    setResult(null)
  }, [policyKey])

  if (!policyKey) return null
  const p = policies.find((x) => x.key === policy)

  async function send() {
    setBusy(true)
    setError('')
    try {
      const { data } = await api.post('/superadmin/policies/announce', { policy, summary: summary.trim() })
      setResult(data.data)
    } catch (err) {
      const errs = err.response?.data?.errors
      setError((errs && Object.values(errs)[0]?.[0]) || err.response?.data?.message || 'Failed.')
      setConfirm(false)
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open onClose={result ? onDone : onClose} title="Announce policy update" size="lg">
      {result ? (
        <div className="space-y-4">
          <p className="text-sm text-text">
            Queued {result.queued.toLocaleString()} email(s). Accounts that already received this version were skipped.
          </p>
          <div className="flex justify-end">
            <Button onClick={onDone}>Done</Button>
          </div>
        </div>
      ) : (
        <div className="space-y-4">
          {error && <div className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
          <Field label="Policy">
            <Select value={policy} onChange={(e) => setPolicy(e.target.value)}>
              {policies.map((x) => (
                <option key={x.key} value={x.key}>
                  {x.name} (v{x.version})
                </option>
              ))}
            </Select>
          </Field>
          <Field label="What changed" hint="Shown in the email. Plain language, a few sentences.">
            <textarea
              className="min-h-[120px] w-full rounded-lg border border-border bg-bg px-3 py-2 text-sm text-text focus:outline-none focus:ring-2 focus:ring-accent/40"
              value={summary}
              onChange={(e) => setSummary(e.target.value)}
              maxLength={2000}
            />
          </Field>
          <div className="rounded-xl border border-warning/40 bg-warning-soft px-4 py-3 text-sm text-warning">
            This emails <strong>{recipients.toLocaleString()}</strong> account(s) - every live account, including suspended
            ones - about version <span className="font-mono">{p?.version}</span>. It ignores email preferences (legal notice)
            and is sent once per account per version.
          </div>
          {!confirm ? (
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={onClose}>
                Cancel
              </Button>
              <Button onClick={() => setConfirm(true)} disabled={summary.trim().length < 10}>
                Continue
              </Button>
            </div>
          ) : (
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setConfirm(false)}>
                Back
              </Button>
              <Button variant="danger" onClick={send} disabled={busy}>
                {busy ? 'Sending…' : `Send to ${recipients.toLocaleString()} accounts`}
              </Button>
            </div>
          )}
        </div>
      )}
    </Modal>
  )
}
