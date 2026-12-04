import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { ArrowRight, Plus, Workflow } from 'lucide-react'
import { useAuth } from '../auth/AuthContext'
import { dash } from '../lib/paths'
import api from '../lib/api'
import { Button, EmptyState, Field, Input, Modal, PageHeader } from '../components/ui'
import SkeletonGroup, { SkeletonTable } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import StatusPill from '../components/StatusPill'
import LoadError from '../components/LoadError'
import TableCard, { STICKY_HEAD, ViewportPage } from '../components/TableCard'
import { formatDate } from '../lib/dates'
import { STARTERS, eventLabel } from '../lib/automation'

export default function Automations() {
  const { account, can } = useAuth()
  const navigate = useNavigate()
  const [page, setPage] = useState(null)
  const [loadError, setLoadError] = useState(null)
  const [creating, setCreating] = useState(false)
  const gate = useSkeletonGate(!!page)
  const canWrite = can('automations.write')

  function load() {
    setLoadError(null)
    api.get('/automations', { params: { per_page: 100 } }).then((r) => setPage(r.data)).catch(setLoadError)
  }
  useEffect(load, [])

  const newButton = canWrite && (
    <Button onClick={() => setCreating(true)}>
      <Plus className="h-4 w-4" /> New automation
    </Button>
  )

  return (
    <ViewportPage>
      <PageHeader
        title="Automations"
        action={newButton}
      />

      {loadError && !page ? (
        <LoadError error={loadError} onRetry={load} />
      ) : !gate.ready ? (
        gate.showSkeleton && (
          <SkeletonGroup>
            <SkeletonTable cols={4} rows={5} />
          </SkeletonGroup>
        )
      ) : page.data.length === 0 ? (
        <EmptyState
          icon={Workflow}
          title="No automations yet"
          description="Start from a template - a welcome series, an abandoned checkout, a trial reminder - or build your own."
          action={newButton}
        />
      ) : (
        <TableCard>
          <table className="w-full text-sm">
            <thead className={STICKY_HEAD}>
              <tr className="border-b border-border text-left text-xs text-muted">
                <th className="px-5 py-2.5 font-medium">Name</th>
                <th className="px-5 py-2.5 font-medium">Status</th>
                <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Trigger</th>
                <th className="hidden px-5 py-2.5 font-medium md:table-cell">In progress</th>
                <th className="hidden px-5 py-2.5 font-medium lg:table-cell">Updated</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-border">
              {page.data.map((row) => (
                <tr
                  key={row.id}
                  onClick={() => navigate(dash(account, `/automations/${row.id}`))}
                  className="cursor-pointer hover:bg-surface-2"
                >
                  <td className="max-w-xs px-5 py-3">
                    <div className="truncate text-text">{row.name}</div>
                    <div className="text-xs text-muted">
                      {row.steps_count} {row.steps_count === 1 ? 'step' : 'steps'} · {row.runs_total} runs
                    </div>
                  </td>
                  <td className="px-5 py-3">
                    <StatusPill status={row.status} />
                  </td>
                  <td className="hidden max-w-[14rem] truncate px-5 py-3 font-mono text-xs text-muted sm:table-cell">
                    {row.trigger_event ? eventLabel(row.trigger_event) : '-'}
                  </td>
                  <td className="hidden px-5 py-3 text-xs text-muted md:table-cell">{row.runs_active}</td>
                  <td className="hidden px-5 py-3 text-xs text-muted lg:table-cell">{formatDate(row.updated_at)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </TableCard>
      )}

      <NewAutomationModal
        open={creating}
        onClose={() => setCreating(false)}
        onCreated={(a) => navigate(dash(account, `/automations/${a.id}`))}
      />
    </ViewportPage>
  )
}

function NewAutomationModal({ open, onClose, onCreated }) {
  const [starter, setStarter] = useState('welcome')
  const [name, setName] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  async function create() {
    const chosen = STARTERS.find((s) => s.id === starter)
    setBusy(true)
    setError('')
    try {
      const { data } = await api.post('/automations', {
        name: name.trim() || (chosen.id === 'blank' ? 'Untitled automation' : chosen.name),
        ...chosen.graph(),
      })
      onCreated(data.data)
    } catch (err) {
      setError(err.response?.data?.message || 'Could not create the automation.')
      setBusy(false)
    }
  }

  return (
    <Modal open={open} onClose={onClose} title="New automation" size="lg">
      <div className="space-y-4">
        <div className="grid gap-2 sm:grid-cols-2">
          {STARTERS.map((s) => (
            <button
              key={s.id}
              type="button"
              onClick={() => setStarter(s.id)}
              className={`rounded-xl border p-3 text-left transition-colors ${
                starter === s.id ? 'border-accent bg-accent-soft' : 'border-border hover:border-accent/50'
              }`}
            >
              <div className="text-sm font-medium text-text">{s.name}</div>
              <div className="mt-0.5 text-xs text-muted">{s.description}</div>
            </button>
          ))}
        </div>
        <Field label="Name" hint="optional">
          <Input value={name} onChange={(e) => setName(e.target.value)} placeholder={STARTERS.find((s) => s.id === starter)?.name} />
        </Field>
        {error && <p className="text-sm text-danger">{error}</p>}
        <div className="flex justify-end gap-2">
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button onClick={create} disabled={busy}>
            Create <ArrowRight className="h-4 w-4" />
          </Button>
        </div>
      </div>
    </Modal>
  )
}
