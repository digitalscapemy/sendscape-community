import { useEffect, useMemo, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { ArrowLeft, ListTree, XCircle } from 'lucide-react'
import api from '../../lib/api'
import { useAuth } from '../../auth/AuthContext'
import { Button, Card, EmptyState, Spinner } from '../ui'
import StatusPill from '../StatusPill'
import Pager from '../Pager'
import TableCard, { STICKY_HEAD } from '../TableCard'
import usePerPage from '../../lib/usePerPage'
import { formatDateTimeShort } from '../../lib/dates'
import { RUN_PILL, STEP_STATUS_PILL, STEP_TYPES, runStatuses } from '../../lib/automation'
import Canvas from './Canvas'

const FILTERS = [
  { value: '', label: 'All' },
  { value: 'running', label: 'Running' },
  { value: 'waiting', label: 'Waiting' },
  { value: 'completed', label: 'Completed' },
  { value: 'failed', label: 'Failed' },
  { value: 'cancelled', label: 'Cancelled' },
]

function duration(run) {
  if (!run.started_at || !run.completed_at) return null
  const s = Math.max(0, (new Date(run.completed_at) - new Date(run.started_at)) / 1000)
  if (s < 60) return `${Math.round(s)}s`
  if (s < 3600) return `${Math.round(s / 60)}m`
  if (s < 86400) return `${Math.round(s / 3600)}h`
  return `${Math.round(s / 86400)}d`
}

export default function AutomationRuns({ automationId, layout = {} }) {
  const [params, setParams] = useSearchParams()
  const runId = params.get('run')
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(null)
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('automation-runs', 25)
  const [error, setError] = useState(null)

  useEffect(() => {
    if (runId) return
    setError(null)
    api
      .get(`/automations/${automationId}/runs`, { params: { status: status || undefined, page: pageNum, per_page: perPage } })
      .then((r) => setPage(r.data))
      .catch(setError)
  }, [automationId, status, pageNum, perPage, runId])

  if (runId) {
    return <RunDetail runId={runId} layout={layout} onBack={() => setParams({ tab: 'runs' }, { replace: true })} />
  }

  return (
    <div className="flex flex-col md:min-h-0 md:flex-1">
      <div className="mb-3 flex flex-wrap gap-1.5">
        {FILTERS.map((f) => (
          <button
            key={f.value}
            onClick={() => {
              setStatus(f.value)
              setPageNum(1)
            }}
            className={`h-8 rounded-lg px-3 text-sm transition-colors ${
              status === f.value ? 'bg-surface-2 font-medium text-text' : 'text-muted hover:bg-surface'
            }`}
          >
            {f.label}
          </button>
        ))}
      </div>

      {error ? (
        <p className="text-sm text-danger">Could not load runs.</p>
      ) : !page ? (
        <div className="flex justify-center py-12">
          <Spinner />
        </div>
      ) : page.data.length === 0 ? (
        <EmptyState
          icon={ListTree}
          title="No runs yet"
          description="Each time the trigger event arrives for a contact, a run appears here with the path it took."
        />
      ) : (
        <>
          <TableCard>
            <table className="w-full text-sm">
              <thead className={STICKY_HEAD}>
                <tr className="border-b border-border text-left text-xs text-muted">
                  <th className="px-5 py-2.5 font-medium">Contact</th>
                  <th className="px-5 py-2.5 font-medium">Status</th>
                  <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Started</th>
                  <th className="hidden px-5 py-2.5 font-medium md:table-cell">Duration</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {page.data.map((run) => (
                  <tr
                    key={run.id}
                    onClick={() => setParams({ tab: 'runs', run: String(run.id) }, { replace: true })}
                    className="cursor-pointer hover:bg-surface-2"
                  >
                    <td className="max-w-[16rem] truncate px-5 py-3 text-text">{run.contact?.email || 'Deleted contact'}</td>
                    <td className="px-5 py-3">
                      <StatusPill {...(RUN_PILL[run.status] || { status: run.status })} />
                    </td>
                    <td className="hidden px-5 py-3 text-xs text-muted sm:table-cell">{formatDateTimeShort(run.started_at)}</td>
                    <td className="hidden px-5 py-3 text-xs text-muted md:table-cell">
                      {duration(run) || (run.status === 'waiting' && run.wake_at ? `until ${formatDateTimeShort(run.wake_at)}` : '-')}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </TableCard>
          <Pager
            page={page}
            perPage={perPage}
            onPerPage={(v) => {
              setPerPage(v)
              setPageNum(1)
            }}
            onPage={setPageNum}
            noun={['run', 'runs']}
          />
        </>
      )}
    </div>
  )
}

function RunDetail({ runId, layout, onBack }) {
  const { can } = useAuth()
  const [run, setRun] = useState(null)
  const [error, setError] = useState(null)
  const [selected, setSelected] = useState(null)
  const [cancelling, setCancelling] = useState(false)

  useEffect(() => {
    let alive = true
    let timer
    const tick = () =>
      api
        .get(`/automation-runs/${runId}`)
        .then((r) => {
          if (!alive) return
          setRun(r.data.data)
          // Follow a live run; stop polling once it settles.
          if (['running', 'waiting'].includes(r.data.data.status)) timer = setTimeout(tick, 5000)
        })
        .catch((e) => alive && setError(e))
    tick()
    return () => {
      alive = false
      clearTimeout(timer)
    }
  }, [runId])

  // Last status per step key - a step can only run once per run, but be safe.
  const statuses = useMemo(() => runStatuses(run), [run])

  if (error) return <p className="text-sm text-danger">Could not load this run.</p>
  if (!run) {
    return (
      <div className="flex justify-center py-12">
        <Spinner />
      </div>
    )
  }

  const shown = selected ? run.steps.filter((s) => s.key === selected) : run.steps

  async function cancel() {
    setCancelling(true)
    try {
      const { data } = await api.post(`/automation-runs/${run.id}/cancel`)
      setRun(data.data)
    } finally {
      setCancelling(false)
    }
  }

  return (
    <div className="flex flex-col gap-4 md:min-h-0 md:flex-1">
      <div className="flex flex-wrap items-center gap-2">
        <Button variant="ghost" size="sm" onClick={onBack}>
          <ArrowLeft className="h-4 w-4" /> All runs
        </Button>
        <span className="truncate text-sm text-text">{run.contact?.email || 'Deleted contact'}</span>
        <StatusPill {...(RUN_PILL[run.status] || { status: run.status })} />
        {['running', 'waiting'].includes(run.status) && can('automations.write') && (
          <Button variant="outline" size="sm" className="ml-auto" onClick={cancel} disabled={cancelling}>
            <XCircle className="h-4 w-4" /> Cancel run
          </Button>
        )}
      </div>
      {run.error && <div className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{run.error}</div>}

      <div className="flex flex-col gap-4 lg:min-h-0 lg:flex-1 lg:flex-row">
        <Card className="h-[55vh] min-w-0 overflow-hidden lg:h-auto lg:flex-1">
          {run.graph && (
            <Canvas graph={run.graph} editable={false} positions={layout} statuses={statuses} selected={selected} onSelect={setSelected} />
          )}
        </Card>

        <Card className="space-y-3 overflow-y-auto p-4 lg:w-[400px] lg:shrink-0">
          <div className="text-xs text-muted">
            Started {formatDateTimeShort(run.started_at)}
            {run.completed_at && <> · finished {formatDateTimeShort(run.completed_at)}</>}
            {run.status === 'waiting' && run.wake_at && <> · resumes {formatDateTimeShort(run.wake_at)}</>}
            {run.status === 'waiting' && run.waiting_for && <> · waiting for <span className="font-mono">{run.waiting_for}</span></>}
          </div>

          <details className="rounded-lg border border-border" open={!selected}>
            <summary className="cursor-pointer px-3 py-2 text-xs font-medium text-text">Trigger event payload</summary>
            <pre className="overflow-x-auto border-t border-border p-3 font-mono text-[11px] text-muted">
              {JSON.stringify(run.event, null, 2)}
            </pre>
          </details>

          {selected && (
            <button type="button" onClick={() => setSelected(null)} className="text-xs text-accent hover:underline">
              Show every step
            </button>
          )}
          {shown.length === 0 && (
            <p className="text-xs text-muted">{selected ? 'This step did not run.' : 'Starting…'}</p>
          )}
          {shown.map((s, i) => {
            const def = STEP_TYPES[s.type]
            return (
              <div key={`${s.key}-${i}`} className="rounded-lg border border-border p-3">
                <div className="flex items-center gap-2">
                  {def?.icon && <def.icon className="h-4 w-4 text-muted" />}
                  <span className="min-w-0 flex-1 truncate text-sm text-text">{def?.label || s.type}</span>
                  <StatusPill {...(STEP_STATUS_PILL[s.status] || { status: s.status })} />
                </div>
                <div className="mt-1 font-mono text-[11px] text-muted">
                  {s.key} · {formatDateTimeShort(s.started_at)}
                </div>
                {s.error && <div className="mt-2 text-xs text-danger">{s.error}</div>}
                {s.output && Object.keys(s.output).length > 0 && (
                  <pre className="mt-2 overflow-x-auto rounded bg-surface-2 p-2 font-mono text-[11px] text-muted">
                    {JSON.stringify(s.output, null, 2)}
                  </pre>
                )}
              </div>
            )
          })}
        </Card>
      </div>
    </div>
  )
}
