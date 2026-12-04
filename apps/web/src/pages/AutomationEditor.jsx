import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom'
import { ArrowLeft, FlaskConical, Play, Save, Sparkles, Square, Trash2, X } from 'lucide-react'
import { useAuth } from '../auth/AuthContext'
import { dash } from '../lib/paths'
import api from '../lib/api'
import useDomains from '../lib/useDomains'
import { Button, Card, Field, Input, Modal, Spinner } from '../components/ui'
import StatusPill from '../components/StatusPill'
import SlideOver from '../components/SlideOver'
import LoadError from '../components/LoadError'
import SkeletonGroup, { SkeletonPageHeader, SkeletonList } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import { ViewportPage } from '../components/TableCard'
import Canvas, { NODE_H } from '../components/automation/Canvas'
import StepInspector from '../components/automation/StepInspector'
import StepPalette from '../components/automation/StepPalette'
import AiBuildModal from '../components/automation/AiBuildModal'
import AutomationRuns from '../components/automation/AutomationRuns'
import {
  PALETTE_GROUPS,
  RUN_PILL,
  STEP_TYPES,
  addStep,
  connect,
  disconnect,
  insertStep,
  removeStep,
  runStatuses,
  updateStep,
} from '../lib/automation'
import { SANDBOX_DOMAIN } from '../lib/snippets'

const SHIFT = NODE_H + 72

// Every step reachable from `start`, `start` included.
function downstream(graph, start) {
  const seen = new Set()
  const stack = [start]
  while (stack.length) {
    const k = stack.pop()
    if (seen.has(k)) continue
    seen.add(k)
    graph.connections.filter((c) => c.from === k).forEach((c) => stack.push(c.to))
  }
  return seen
}

// Make room below a spliced-in step: push what used to follow it down.
function shiftDown(positions, graph, start) {
  if (!start || !Object.keys(positions).length) return positions
  const next = { ...positions }
  for (const k of downstream(graph, start)) if (next[k]) next[k] = { ...next[k], y: next[k].y + SHIFT }
  return next
}

function useWide(query = '(min-width: 1024px)') {
  const [wide, setWide] = useState(() => typeof window !== 'undefined' && window.matchMedia(query).matches)
  useEffect(() => {
    const mq = window.matchMedia(query)
    const on = () => setWide(mq.matches)
    mq.addEventListener('change', on)
    return () => mq.removeEventListener('change', on)
  }, [query])
  return wide
}

export default function AutomationEditor() {
  const { id } = useParams()
  const { account, can } = useAuth()
  const navigate = useNavigate()
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') === 'runs' ? 'runs' : 'editor'
  const canWrite = can('automations.write')
  const wide = useWide()
  const domains = useDomains()

  const [automation, setAutomation] = useState(null)
  const [graph, setGraph] = useState(null)
  const [name, setName] = useState('')
  const [dirty, setDirty] = useState(false)
  const [issues, setIssues] = useState([])
  const [selected, setSelected] = useState(null)
  const [adding, setAdding] = useState(null) // {from, branch}
  const [busy, setBusy] = useState(null) // 'save' | 'status' | 'delete'
  const [notice, setNotice] = useState(null) // {tone, text}
  const [testing, setTesting] = useState(false)
  const [loadError, setLoadError] = useState(null)
  const [events, setEvents] = useState([])
  const [groups, setGroups] = useState([])
  const [propertyKeys, setPropertyKeys] = useState([])
  const [positions, setPositions] = useState({})
  const [fitKey, setFitKey] = useState(0)
  const [aiOpen, setAiOpen] = useState(false)
  const [aiAvailable, setAiAvailable] = useState(false)
  const [testRun, setTestRun] = useState(null)
  const layoutTimer = useRef(null)
  const gate = useSkeletonGate(!!automation)

  function hydrate(a) {
    setAutomation(a)
    setGraph({ steps: a.steps, connections: a.connections })
    setName(a.name)
    setIssues(a.issues || [])
    setPositions(a.layout && !Array.isArray(a.layout) ? a.layout : {})
    setDirty(false)
  }

  function load() {
    setLoadError(null)
    api.get(`/automations/${id}`).then((r) => hydrate(r.data.data)).catch(setLoadError)
  }

  useEffect(load, [id])
  useEffect(() => {
    api.get('/events').then((r) => {
      const defs = r.data.data.map((e) => ({ name: e.name, schema: e.schema || {} }))
      const extra = (r.data.undefined || []).map((n) => ({ name: n, schema: {} }))
      setEvents([...defs, ...extra])
    })
    api.get('/contact-groups').then((r) => setGroups(r.data.data)).catch(() => {})
    api.get('/contacts/property-keys').then((r) => setPropertyKeys(r.data.data)).catch(() => {})
    api.get('/auth/config').then((r) => setAiAvailable(!!r.data.automation_ai)).catch(() => {})
  }, [])

  // Follow a test run live on the canvas.
  const testRunId = testRun?.id
  const testLive = !!testRun && ['running', 'waiting'].includes(testRun.status)
  useEffect(() => {
    if (!testRunId || !testLive) return
    const t = setTimeout(() => {
      api.get(`/automation-runs/${testRunId}`).then((r) => setTestRun(r.data.data)).catch(() => {})
    }, 2000)
    return () => clearTimeout(t)
  }, [testRunId, testLive, testRun])

  // Unsaved changes survive a misclick on the browser's back button.
  useEffect(() => {
    if (!dirty) return
    const warn = (e) => {
      e.preventDefault()
      e.returnValue = ''
    }
    window.addEventListener('beforeunload', warn)
    return () => window.removeEventListener('beforeunload', warn)
  }, [dirty])

  const issueMap = useMemo(() => {
    const m = {}
    for (const i of issues) if (i.step && !m[i.step]) m[i.step] = i.message
    return m
  }, [issues])

  const ctx = useMemo(() => {
    if (!graph) return {}
    const trigger = graph.steps.find((s) => s.type === 'trigger')
    const triggerSchema = events.find((e) => e.name === trigger?.config?.event_name)?.schema || {}
    return {
      events,
      groups,
      domains,
      propertyKeys,
      triggerFields: Object.keys(triggerSchema),
      waitEvents: [...new Set(graph.steps.filter((s) => s.type === 'wait_for_event' && s.config?.event_name).map((s) => s.config.event_name))],
    }
  }, [graph, events, groups, domains, propertyKeys])

  const change = useCallback((next) => {
    setGraph(next)
    setDirty(true)
    setNotice(null)
  }, [])

  const onAdd = useCallback((from, branch) => canWrite && setAdding({ from, branch }), [canWrite])
  const onSelect = useCallback((key) => setSelected(key), [])

  // Canvas positions are display data: saved on their own, a moment after
  // the last move, without touching the graph or minting a version.
  const persistLayout = useCallback(
    (next) => {
      clearTimeout(layoutTimer.current)
      layoutTimer.current = setTimeout(() => {
        api.patch(`/automations/${id}`, { layout: next }).catch(() => {})
      }, 800)
    },
    [id],
  )
  useEffect(() => () => clearTimeout(layoutTimer.current), [])

  // The first move freezes the whole current layout, so nothing else jumps.
  const onMove = useCallback(
    (key, pos, resolved) => {
      setPositions((p) => {
        const next = { ...resolved, ...p, [key]: pos }
        if (canWrite) persistLayout(next)
        return next
      })
    },
    [canWrite, persistLayout],
  )

  function pick(type) {
    const existing = graph.connections.find((c) => c.from === adding.from && (c.type || 'default') === adding.branch)
    const { graph: next, key } = insertStep(graph, adding.from, adding.branch, type)
    change(next)
    if (existing) setPositions((p) => shiftDown(p, graph, existing.to))
    setAdding(null)
    setSelected(key)
  }

  function onDropStep(type, position, splice, resolved) {
    if (splice) {
      const existing = graph.connections.find((c) => c.from === splice.from && (c.type || 'default') === splice.branch)
      const { graph: next, key } = insertStep(graph, splice.from, splice.branch, type)
      change(next)
      setPositions((p) => ({ ...shiftDown({ ...resolved, ...p }, graph, existing?.to), [key]: position }))
      setSelected(key)
    } else {
      const { graph: next, key } = addStep(graph, type)
      change(next)
      setPositions((p) => ({ ...resolved, ...p, [key]: position }))
      setSelected(key)
    }
  }

  // Palette click: place the step under the lowest one on the canvas.
  function addFromPalette(type) {
    const placed = Object.values(positions)
    const { graph: next, key } = addStep(graph, type)
    change(next)
    if (placed.length) {
      const low = placed.reduce((a, b) => (b.y > a.y ? b : a))
      setPositions((p) => ({ ...p, [key]: { x: low.x, y: low.y + SHIFT } }))
    }
    setSelected(key)
  }

  const onConnect = useCallback((from, branch, to) => change(connect(graph, from, branch, to)), [graph, change])
  const onDisconnect = useCallback((from, branch) => change(disconnect(graph, from, branch)), [graph, change])
  const onRefuse = useCallback((text) => setNotice({ tone: 'warning', text }), [])

  function remove(key) {
    change(removeStep(graph, key))
    setSelected((s) => (s === key ? null : s))
  }

  function tidy() {
    setPositions({})
    if (canWrite) persistLayout({})
    setFitKey((k) => k + 1)
  }

  function applyDraft(draft) {
    change({ steps: draft.steps, connections: draft.connections })
    setIssues(draft.issues || [])
    if (draft.name && (!name.trim() || name.trim() === 'Untitled automation')) setName(draft.name)
    setPositions({})
    setSelected(null)
    setAiOpen(false)
    setFitKey((k) => k + 1)
    setNotice({ tone: 'success', text: 'Draft ready. Review each step, then Save.' })
  }

  async function save(extra = {}) {
    setBusy(extra.status ? 'status' : 'save')
    setNotice(null)
    clearTimeout(layoutTimer.current)
    try {
      const { data } = await api.patch(`/automations/${id}`, {
        name: name.trim() || 'Untitled automation',
        ...graph,
        layout: positions,
        ...extra,
      })
      hydrate(data.data)
      const left = data.data.issues?.length || 0
      setNotice(
        extra.status === 'enabled'
          ? { tone: 'success', text: 'Enabled. New events now start runs.' }
          : left
            ? { tone: 'warning', text: `Saved. ${left} step${left > 1 ? 's need' : ' needs'} finishing before you can enable it.` }
            : { tone: 'success', text: 'Saved.' },
      )
      return true
    } catch (err) {
      const body = err.response?.data
      if (body?.issues) setIssues(body.issues)
      const firstField = body?.errors && Object.values(body.errors)[0]?.[0]
      setNotice({ tone: 'danger', text: firstField || body?.message || 'Could not save.' })
      return false
    } finally {
      setBusy(null)
    }
  }

  async function stop() {
    setBusy('status')
    try {
      await api.post(`/automations/${id}/stop`)
      setAutomation((a) => ({ ...a, status: 'disabled' }))
      setNotice({ tone: 'success', text: 'Stopped. Runs already in progress will finish; no new ones start.' })
    } catch (err) {
      setNotice({ tone: 'danger', text: err.response?.data?.message || 'Could not stop the automation.' })
    } finally {
      setBusy(null)
    }
  }

  async function destroy() {
    if (!window.confirm('Delete this automation and its run history? Runs in progress stop.')) return
    setBusy('delete')
    try {
      await api.delete(`/automations/${id}`)
      navigate(dash(account, '/automations'))
    } catch (err) {
      setNotice({ tone: 'danger', text: err.response?.data?.message || 'Could not delete the automation.' })
      setBusy(null)
    }
  }

  if (loadError && !automation) {
    return <LoadError error={loadError} onRetry={load} backTo={dash(account, '/automations')} backLabel="Automations" />
  }
  if (!gate.ready) {
    return gate.showSkeleton ? (
      <SkeletonGroup>
        <SkeletonPageHeader />
        <SkeletonList />
      </SkeletonGroup>
    ) : null
  }

  const enabled = automation.status === 'enabled'
  const selectedStep = graph.steps.find((s) => s.key === selected)
  const inspector = selectedStep && (
    <StepInspector
      key={selectedStep.key}
      step={selectedStep}
      issue={issueMap[selectedStep.key]}
      ctx={ctx}
      readOnly={!canWrite}
      onChange={(config) => change(updateStep(graph, selectedStep.key, config))}
      onDelete={() => remove(selectedStep.key)}
    />
  )

  return (
    <ViewportPage>
      {/* Header */}
      <div className="mb-4 flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
        <div className="flex min-w-0 items-center gap-2">
          <Link
            to={dash(account, '/automations')}
            aria-label="Back to automations"
            className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-muted hover:bg-surface hover:text-text"
          >
            <ArrowLeft className="h-4 w-4" />
          </Link>
          <input
            value={name}
            disabled={!canWrite}
            onChange={(e) => {
              setName(e.target.value)
              setDirty(true)
            }}
            aria-label="Automation name"
            className="min-w-0 flex-1 rounded-lg bg-transparent px-1.5 py-1 text-xl font-semibold text-text hover:bg-surface focus:bg-surface focus:outline-none focus:ring-2 focus:ring-accent/40"
          />
          <StatusPill status={automation.status} />
        </div>
        {canWrite && (
          <div className="flex flex-wrap items-center gap-2">
            <Button variant="ghost" size="sm" onClick={destroy} disabled={!!busy} aria-label="Delete automation">
              <Trash2 className="h-4 w-4" />
            </Button>
            {aiAvailable && (
              <Button variant="outline" size="sm" onClick={() => setAiOpen(true)} disabled={!!busy}>
                <Sparkles className="h-4 w-4" /> Build with AI
              </Button>
            )}
            <Button
              variant="outline"
              size="sm"
              disabled={!!busy}
              onClick={async () => {
                if (dirty && !(await save())) return
                setTesting(true)
              }}
            >
              <FlaskConical className="h-4 w-4" /> Test
            </Button>
            <Button variant="secondary" size="sm" onClick={() => save()} disabled={!dirty || !!busy}>
              {busy === 'save' ? <Spinner className="h-4 w-4" /> : <Save className="h-4 w-4" />} Save
            </Button>
            {enabled ? (
              <Button size="sm" variant="outline" onClick={stop} disabled={!!busy}>
                <Square className="h-4 w-4" /> Stop
              </Button>
            ) : (
              <Button size="sm" onClick={() => save({ status: 'enabled' })} disabled={!!busy}>
                {busy === 'status' ? <Spinner className="h-4 w-4" /> : <Play className="h-4 w-4" />} Enable
              </Button>
            )}
          </div>
        )}
      </div>

      {notice && (
        <div
          className={`mb-3 rounded-lg px-3 py-2 text-sm ${
            { success: 'bg-success-soft text-success', warning: 'bg-warning-soft text-warning', danger: 'bg-danger-soft text-danger' }[notice.tone]
          }`}
        >
          {notice.text}
        </div>
      )}

      {/* Tabs */}
      <div className="mb-3 flex gap-1.5">
        {[
          { id: 'editor', label: 'Editor' },
          { id: 'runs', label: `Runs${automation.runs_total ? ` · ${automation.runs_total}` : ''}` },
        ].map((t) => (
          <button
            key={t.id}
            onClick={() => setParams(t.id === 'editor' ? {} : { tab: t.id }, { replace: true })}
            className={`h-8 rounded-lg px-3 text-sm transition-colors ${
              tab === t.id ? 'bg-accent-soft font-medium text-accent' : 'text-muted hover:bg-surface'
            }`}
          >
            {t.label}
          </button>
        ))}
        {dirty && tab === 'editor' && <span className="ml-auto self-center text-xs text-muted">Unsaved changes</span>}
      </div>

      {tab === 'editor' && testRun && (
        <div className="mb-3 flex flex-wrap items-center gap-2 rounded-lg border border-accent/30 bg-accent-soft px-3 py-2 text-sm">
          <FlaskConical className="h-4 w-4 text-accent" />
          <span className="text-text">Test run for {testRun.contact?.email || 'a contact'}</span>
          <StatusPill {...(RUN_PILL[testRun.status] || { status: testRun.status })} />
          {testLive && <span className="text-xs text-muted">following it live</span>}
          <div className="ml-auto flex items-center gap-1">
            <Button variant="ghost" size="sm" onClick={() => setParams({ tab: 'runs', run: String(testRun.id) }, { replace: true })}>
              Open in Runs
            </Button>
            <Button variant="ghost" size="sm" onClick={() => setTestRun(null)} aria-label="Exit test view">
              <X className="h-4 w-4" />
            </Button>
          </div>
        </div>
      )}

      {tab === 'editor' ? (
        <div className="flex h-[70vh] gap-4 md:h-auto md:min-h-0 md:flex-1">
          {wide && canWrite && (
            <Card className="w-56 shrink-0 overflow-y-auto p-3">
              <StepPalette onPick={addFromPalette} />
            </Card>
          )}
          <Card className="relative min-w-0 flex-1 overflow-hidden">
            <Canvas
              graph={graph}
              editable={canWrite}
              positions={positions}
              selected={selected}
              onSelect={onSelect}
              onAdd={onAdd}
              onConnect={onConnect}
              onDisconnect={onDisconnect}
              onRemove={remove}
              onDropStep={onDropStep}
              onMove={onMove}
              onTidy={tidy}
              onRefuse={onRefuse}
              editor={wide ? inspector : null}
              centerOnSelect={wide}
              fitKey={fitKey}
              issues={issueMap}
              statuses={testRun ? runStatuses(testRun) : null}
              ctx={ctx}
            />
          </Card>
        </div>
      ) : (
        <AutomationRuns automationId={id} layout={positions} />
      )}

      {!wide && (
        <SlideOver open={!!selectedStep && tab === 'editor'} onClose={() => setSelected(null)} title="Step">
          {inspector}
        </SlideOver>
      )}

      <StepPicker open={!!adding} onClose={() => setAdding(null)} onPick={pick} />

      <TestModal
        open={testing}
        onClose={() => setTesting(false)}
        automationId={id}
        fields={ctx.triggerFields || []}
        onDone={(run) => {
          setTesting(false)
          setSelected(null)
          setTestRun(run)
        }}
      />

      <AiBuildModal open={aiOpen} onClose={() => setAiOpen(false)} current={graph} onDraft={applyDraft} />
    </ViewportPage>
  )
}

function StepPicker({ open, onClose, onPick }) {
  return (
    <Modal open={open} onClose={onClose} title="Add a step" size="lg">
      <div className="space-y-4">
        {PALETTE_GROUPS.map((group) => (
          <div key={group}>
            <div className="mb-1.5 text-[11px] font-medium uppercase tracking-wide text-muted">{group}</div>
            <div className="grid gap-2 sm:grid-cols-2">
              {Object.entries(STEP_TYPES)
                .filter(([, d]) => d.group === group)
                .map(([type, d]) => (
                  <button
                    key={type}
                    type="button"
                    onClick={() => onPick(type)}
                    className="flex items-start gap-3 rounded-xl border border-border p-3 text-left transition-colors hover:border-accent/60 hover:bg-surface-2"
                  >
                    <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent">
                      <d.icon className="h-4 w-4" />
                    </span>
                    <span className="min-w-0">
                      <span className="block text-sm font-medium text-text">{d.label}</span>
                      <span className="block text-xs text-muted">{d.description}</span>
                    </span>
                  </button>
                ))}
            </div>
          </div>
        ))}
      </div>
    </Modal>
  )
}

function TestModal({ open, onClose, automationId, fields, onDone }) {
  const [email, setEmail] = useState(`delivered@${SANDBOX_DOMAIN}`)
  const [payload, setPayload] = useState('{}')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    if (open) setPayload(JSON.stringify(Object.fromEntries(fields.map((f) => [f, ''])), null, 2))
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open])

  async function run() {
    let parsed
    try {
      parsed = JSON.parse(payload || '{}')
    } catch {
      setError('The payload is not valid JSON.')
      return
    }
    setBusy(true)
    setError('')
    try {
      const { data } = await api.post(`/automations/${automationId}/test`, { email, payload: parsed })
      onDone(data.data)
    } catch (err) {
      setError(err.response?.data?.message || 'The test could not start.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={open} onClose={onClose} title="Test this automation">
      <div className="space-y-4">
        <p className="text-sm text-muted">
          Starts one run right now, enabled or not. Delays and waits still apply - follow it on the Runs tab.
        </p>
        <Field label="Contact" hint="A sandbox address sends nothing to a real inbox. Any other address must already be a contact.">
          <Input value={email} onChange={(e) => setEmail(e.target.value)} />
        </Field>
        <Field label="Event payload" hint="JSON - what your app would send as payload.">
          <textarea
            value={payload}
            onChange={(e) => setPayload(e.target.value)}
            spellCheck={false}
            className="h-32 w-full resize-y rounded-lg border border-border bg-bg p-3 font-mono text-xs text-text focus:outline-none focus:ring-2 focus:ring-accent/40"
          />
        </Field>
        {error && <p className="text-sm text-danger">{error}</p>}
        <div className="flex justify-end gap-2">
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button onClick={run} disabled={busy}>
            {busy ? <Spinner className="h-4 w-4" /> : <Play className="h-4 w-4" />} Run test
          </Button>
        </div>
      </div>
    </Modal>
  )
}
