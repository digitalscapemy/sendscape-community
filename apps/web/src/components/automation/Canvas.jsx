import { memo, useCallback, useEffect, useMemo, useRef, useState } from 'react'
import {
  BaseEdge,
  EdgeLabelRenderer,
  Handle,
  NodeToolbar,
  Position,
  ReactFlow,
  ReactFlowProvider,
  getSmoothStepPath,
  useReactFlow,
} from '@xyflow/react'
import '@xyflow/react/dist/base.css'
import dagre from '@dagrejs/dagre'
import { AlertCircle, LayoutGrid, Maximize, Minus, Plus, X } from 'lucide-react'
import { STEP_TYPES, connectionProblem, stepSummary, unreachable } from '../../lib/automation'

// The automation canvas, drag-and-drop like Resend's editor: nodes move
// freely (positions are stored per automation, outside the versioned graph),
// wires are drawn from a step's output handle to another step's input, steps
// are dragged in from the palette, and the selected step is edited in a
// popover beside it. Steps with no stored position fall back to a dagre
// layout, so older automations and ones built by the API, MCP or AI open
// tidy. Every edit goes through the graph helpers in lib/automation, which
// refuse loops and wires into the trigger, so the graph stays valid.

export const NODE_W = 288
export const NODE_H = 76
const ADD_W = 136
const ADD_H = 36
const GAP_Y = 72
export const STEP_MIME = 'application/sendscape-step'

function branchesOf(step) {
  return STEP_TYPES[step.type]?.branches || []
}

// Horizontal offset of a branch's handle from the node centre.
function branchDx(branches, index) {
  if (branches.length < 2) return 0
  return index === 0 ? -NODE_W / 4 : NODE_W / 4
}

function dagrePositions(graph) {
  const g = new dagre.graphlib.Graph()
  g.setGraph({ rankdir: 'TB', nodesep: 48, ranksep: GAP_Y, marginx: 24, marginy: 24 })
  g.setDefaultEdgeLabel(() => ({}))
  for (const step of graph.steps) g.setNode(step.key, { width: NODE_W, height: NODE_H })
  for (const c of graph.connections) g.setEdge(c.from, c.to)
  dagre.layout(g)
  const out = {}
  for (const step of graph.steps) {
    const p = g.node(step.key)
    out[step.key] = { x: p.x - NODE_W / 2, y: p.y - NODE_H / 2 }
  }
  return out
}

/**
 * Where every step sits. Stored positions win. With none stored the whole
 * graph is dagre-laid. With some stored, an unplaced step goes just below
 * the step that leads to it (a step added with "+"), else where dagre puts it.
 */
export function resolvePositions(graph, stored = {}) {
  const auto = dagrePositions(graph)
  if (!Object.keys(stored).length) return auto
  const out = {}
  for (const s of graph.steps) if (stored[s.key]) out[s.key] = stored[s.key]
  let progress = true
  while (progress) {
    progress = false
    for (const s of graph.steps) {
      if (out[s.key]) continue
      const inc = graph.connections.find((c) => c.to === s.key && out[c.from])
      if (!inc) continue
      const parent = graph.steps.find((x) => x.key === inc.from)
      const br = branchesOf(parent)
      const i = Math.max(0, br.findIndex((b) => b.type === (inc.type || 'default')))
      out[s.key] = { x: out[inc.from].x + branchDx(br, i), y: out[inc.from].y + NODE_H + GAP_Y }
      progress = true
    }
  }
  for (const s of graph.steps) if (!out[s.key]) out[s.key] = auto[s.key]
  return out
}

function build(graph, pos, editable) {
  const nodes = []
  const edges = []
  for (const step of graph.steps) {
    const p = pos[step.key]
    nodes.push({
      id: step.key,
      type: 'step',
      position: p,
      width: NODE_W,
      height: NODE_H,
      data: { step },
      draggable: editable,
      deletable: editable && step.type !== 'trigger',
    })
    const br = branchesOf(step)
    br.forEach((branch, i) => {
      const conn = graph.connections.find((c) => c.from === step.key && (c.type || 'default') === branch.type)
      if (conn) {
        edges.push({
          id: `${step.key}->${conn.to}:${branch.type}`,
          source: step.key,
          sourceHandle: branch.type,
          target: conn.to,
          targetHandle: 'in',
          type: 'branch',
          deletable: editable,
          data: { from: step.key, branch: branch.type, label: branch.label },
        })
      } else if (editable) {
        const addId = `add:${step.key}:${branch.type}`
        const dx = br.length > 1 ? (i === 0 ? -84 : 84) : 0
        nodes.push({
          id: addId,
          type: 'add',
          position: { x: p.x + NODE_W / 2 - ADD_W / 2 + dx, y: p.y + NODE_H + 44 },
          width: ADD_W,
          height: ADD_H,
          data: { from: step.key, branch: branch.type },
          draggable: false,
          selectable: false,
          deletable: false,
        })
        edges.push({
          id: `${step.key}->${addId}`,
          source: step.key,
          sourceHandle: branch.type,
          target: addId,
          type: 'branch',
          selectable: false,
          deletable: false,
          data: { from: step.key, branch: branch.type, label: branch.label, open: true },
        })
      }
    })
  }
  return { nodes, edges }
}

/**
 * @param graph          {steps, connections}
 * @param editable       drag, wire, drop, delete
 * @param positions      {stepKey: {x, y}} stored layout
 * @param selected       selected step key
 * @param onSelect       (key|null) => void
 * @param onAdd          (from, branchType) => void - open the step picker
 * @param onConnect      (from, branchType, to) => void
 * @param onDisconnect   (from, branchType) => void
 * @param onRemove       (key) => void
 * @param onDropStep     (type, position, splice|null, resolved) => void - splice = {from, branch}
 * @param onMove         (key, {x, y}, resolved) => void - resolved = every step's current position
 * @param onTidy         () => void - forget stored positions
 * @param onRefuse       (message) => void - a wire was refused
 * @param editor         ReactNode shown in the popover beside the selected step
 * @param centerOnSelect pan so the selected step and its popover are in view
 * @param fitKey         change it to re-centre the view
 * @param issues         {stepKey: message}
 * @param statuses       {stepKey: status} - run overlay
 * @param ctx            passed to stepSummary
 */
export default function Canvas(props) {
  return (
    <ReactFlowProvider>
      <CanvasInner {...props} />
    </ReactFlowProvider>
  )
}

function CanvasInner({
  graph,
  editable = true,
  positions = {},
  selected,
  onSelect,
  onAdd,
  onConnect,
  onDisconnect,
  onRemove,
  onDropStep,
  onMove,
  onTidy,
  onRefuse,
  editor = null,
  centerOnSelect = false,
  fitKey,
  issues = {},
  statuses = null,
  ctx = {},
}) {
  const { fitView, screenToFlowPosition, getViewport, setCenter } = useReactFlow()
  const [drag, setDrag] = useState({}) // live positions while a node is dragged
  const dragRef = useRef({})
  const [edgeSel, setEdgeSel] = useState(null)

  const resolved = useMemo(() => resolvePositions(graph, positions), [graph, positions])
  const pos = useMemo(() => ({ ...resolved, ...drag }), [resolved, drag])
  const base = useMemo(() => build(graph, pos, editable), [graph, pos, editable])
  const orphans = useMemo(() => (editable && !statuses ? unreachable(graph) : new Set()), [graph, editable, statuses])
  const visited = useMemo(() => (statuses ? new Set(Object.keys(statuses)) : null), [statuses])

  const nodes = useMemo(
    () =>
      base.nodes.map((n) =>
        n.type === 'step'
          ? {
              ...n,
              selected: selected === n.id,
              data: {
                ...n.data,
                summary: stepSummary(n.data.step, ctx),
                issue: issues[n.id],
                orphan: orphans.has(n.id),
                status: statuses ? statuses[n.id] || 'unreached' : null,
                isSelected: selected === n.id,
                editable,
                editor: selected === n.id ? editor : null,
              },
            }
          : { ...n, data: { ...n.data, onAdd } },
      ),
    [base, ctx, issues, orphans, statuses, selected, editor, editable, onAdd],
  )

  const edges = useMemo(
    () =>
      base.edges.map((e) => ({
        ...e,
        selected: edgeSel === e.id,
        data: {
          ...e.data,
          onAdd: editable && !e.data.open ? onAdd : null,
          onDelete: editable && !e.data.open && edgeSel === e.id ? onDisconnect : null,
          taken: visited ? visited.has(e.source) && visited.has(e.target) : null,
        },
      })),
    [base, editable, onAdd, onDisconnect, edgeSel, visited],
  )

  // Re-centre on request (AI build, tidy up), not on every edit.
  const firstFit = useRef(true)
  useEffect(() => {
    if (firstFit.current) {
      firstFit.current = false
      return
    }
    requestAnimationFrame(() => fitView({ padding: 0.2, duration: 250, maxZoom: 1 }))
  }, [fitKey, fitView])

  const onNodesChange = useCallback(
    (changes) => {
      for (const ch of changes) {
        if (ch.type === 'position' && !ch.id.startsWith('add:')) {
          if (ch.dragging && ch.position) {
            dragRef.current = { ...dragRef.current, [ch.id]: ch.position }
            setDrag(dragRef.current)
          } else if (ch.dragging === false) {
            const p = ch.position || dragRef.current[ch.id]
            const { [ch.id]: _, ...rest } = dragRef.current
            dragRef.current = rest
            setDrag(rest)
            if (p) onMove?.(ch.id, { x: Math.round(p.x), y: Math.round(p.y) }, resolved)
          }
        } else if (ch.type === 'remove' && editable && !ch.id.startsWith('add:')) {
          onRemove?.(ch.id)
        }
      }
    },
    [editable, onMove, onRemove, resolved],
  )

  const onEdgesChange = useCallback(
    (changes) => {
      for (const ch of changes) {
        if (ch.type === 'remove' && editable) {
          const e = base.edges.find((x) => x.id === ch.id)
          if (e && !e.data.open) {
            onDisconnect?.(e.data.from, e.data.branch)
            setEdgeSel(null)
          }
        }
      }
    },
    [base, editable, onDisconnect],
  )

  const isValidConnection = useCallback(
    (c) => !c.target.startsWith('add:') && !connectionProblem(graph, c.source, c.sourceHandle || 'default', c.target),
    [graph],
  )

  const handleConnect = useCallback(
    (c) => {
      const problem = connectionProblem(graph, c.source, c.sourceHandle || 'default', c.target)
      if (problem) onRefuse?.(problem)
      else onConnect?.(c.source, c.sourceHandle || 'default', c.target)
    },
    [graph, onConnect, onRefuse],
  )

  // Bring the popover into view when a step is picked.
  const select = useCallback(
    (key) => {
      onSelect?.(key)
      setEdgeSel(null)
      if (key && centerOnSelect) {
        const p = pos[key]
        if (p) {
          const { zoom } = getViewport()
          setCenter(p.x + NODE_W / 2 + 200 / zoom, p.y + NODE_H / 2 + 120 / zoom, { zoom, duration: 200 })
        }
      }
    },
    [onSelect, pos, getViewport, setCenter, centerOnSelect],
  )

  function spliceTarget(point) {
    // An open "Add step" slot under the cursor.
    for (const n of base.nodes) {
      if (n.type !== 'add') continue
      if (point.x >= n.position.x - 16 && point.x <= n.position.x + ADD_W + 16 && point.y >= n.position.y - 16 && point.y <= n.position.y + ADD_H + 16) {
        return { from: n.data.from, branch: n.data.branch }
      }
    }
    // The midpoint of a wire.
    for (const e of base.edges) {
      if (e.data.open) continue
      const s = pos[e.source]
      const t = pos[e.target]
      if (!s || !t) continue
      const sStep = graph.steps.find((x) => x.key === e.source)
      const br = branchesOf(sStep)
      const i = br.findIndex((b) => b.type === e.data.branch)
      const sx = s.x + NODE_W / 2 + branchDx(br, i)
      const sy = s.y + NODE_H
      const mx = (sx + t.x + NODE_W / 2) / 2
      const my = (sy + t.y) / 2
      if (Math.abs(point.x - mx) < 56 && Math.abs(point.y - my) < 40) return { from: e.data.from, branch: e.data.branch }
    }
    return null
  }

  function onDragOver(e) {
    if (!editable || !e.dataTransfer.types.includes(STEP_MIME)) return
    e.preventDefault()
    e.dataTransfer.dropEffect = 'move'
  }

  function onDrop(e) {
    if (!editable) return
    const type = e.dataTransfer.getData(STEP_MIME)
    if (!type || !STEP_TYPES[type]) return
    e.preventDefault()
    const point = screenToFlowPosition({ x: e.clientX, y: e.clientY })
    const position = { x: Math.round(point.x - NODE_W / 2), y: Math.round(point.y - NODE_H / 2) }
    onDropStep?.(type, position, spliceTarget(point), resolved)
  }

  return (
    <div className="relative h-full w-full" onDragOver={onDragOver} onDrop={onDrop}>
      <ReactFlow
        nodes={nodes}
        edges={edges}
        nodeTypes={NODE_TYPES}
        edgeTypes={EDGE_TYPES}
        onNodesChange={onNodesChange}
        onEdgesChange={onEdgesChange}
        onConnect={handleConnect}
        isValidConnection={isValidConnection}
        onNodeClick={(_, n) => n.type === 'step' && select(n.id)}
        onEdgeClick={(_, e) => editable && !e.data?.open && setEdgeSel(e.id)}
        onPaneClick={() => {
          onSelect?.(null)
          setEdgeSel(null)
        }}
        fitView
        fitViewOptions={{ padding: 0.2, maxZoom: 1 }}
        minZoom={0.25}
        maxZoom={1.5}
        nodesDraggable={editable}
        nodesConnectable={editable}
        elementsSelectable
        nodeDragThreshold={4}
        connectionRadius={36}
        deleteKeyCode={editable ? ['Backspace', 'Delete'] : null}
        selectionKeyCode={null}
        multiSelectionKeyCode={null}
        panOnScroll
        zoomOnDoubleClick={false}
        proOptions={{ hideAttribution: true }}
        className="automation-canvas"
      />
      <ZoomControls onTidy={editable && Object.keys(positions).length ? onTidy : null} />
    </div>
  )
}

function ZoomControls({ onTidy }) {
  const { zoomIn, zoomOut, fitView } = useReactFlow()
  const btn = 'flex h-8 w-8 items-center justify-center text-muted transition-colors hover:bg-surface-2 hover:text-text'
  return (
    <div className="absolute bottom-4 left-4 z-10 flex flex-col overflow-hidden rounded-lg border border-border bg-surface shadow-sm">
      <button type="button" className={btn} onClick={() => zoomIn({ duration: 150 })} aria-label="Zoom in" title="Zoom in">
        <Plus className="h-4 w-4" />
      </button>
      <button type="button" className={`${btn} border-t border-border`} onClick={() => zoomOut({ duration: 150 })} aria-label="Zoom out" title="Zoom out">
        <Minus className="h-4 w-4" />
      </button>
      <button type="button" className={`${btn} border-t border-border`} onClick={() => fitView({ padding: 0.2, duration: 250, maxZoom: 1 })} aria-label="Fit to screen" title="Fit to screen">
        <Maximize className="h-4 w-4" />
      </button>
      {onTidy && (
        <button type="button" className={`${btn} border-t border-border`} onClick={onTidy} aria-label="Tidy up" title="Tidy up">
          <LayoutGrid className="h-4 w-4" />
        </button>
      )}
    </div>
  )
}

const STATUS_RING = {
  completed: 'border-success/60',
  failed: 'border-danger',
  waiting: 'border-warning',
  skipped: 'border-border opacity-70',
  unreached: 'border-border opacity-40',
}

const STATUS_DOT = {
  completed: 'bg-success',
  failed: 'bg-danger',
  waiting: 'bg-warning animate-pulse',
  skipped: 'bg-muted',
}

const HANDLE = '!h-3 !w-3 !min-w-0 !rounded-full !border-2 !border-accent !bg-surface transition-transform hover:!scale-125'
const HANDLE_HIDDEN = '!h-px !w-px !min-w-0 !border-0 !bg-transparent'

const StepNode = memo(function StepNode({ data }) {
  const { step, summary, issue, orphan, status, isSelected, editable, editor } = data
  const def = STEP_TYPES[step.type]
  const Icon = def?.icon
  const isTrigger = step.type === 'trigger'
  const branches = def?.branches || []

  const border = status
    ? STATUS_RING[status]
    : isSelected
      ? 'border-accent ring-2 ring-accent/30'
      : issue && !orphan
        ? 'border-danger/70'
        : orphan
          ? 'border-dashed border-muted/60'
          : 'border-border hover:border-accent/50'

  return (
    <>
      {editor && (
        <NodeToolbar isVisible position={Position.Right} offset={14} align="start">
          <div
            className="nodrag nopan nowheel max-h-[70vh] w-[380px] overflow-y-auto rounded-xl border border-border bg-surface p-5 shadow-xl"
            onKeyDown={(e) => e.stopPropagation()}
          >
            {editor}
          </div>
        </NodeToolbar>
      )}
      <div
        style={{ width: NODE_W, height: NODE_H }}
        className={`relative flex cursor-pointer items-center gap-3 rounded-xl border bg-surface px-3.5 shadow-sm transition-colors ${border}`}
      >
        {!isTrigger && (
          <Handle id="in" type="target" position={Position.Top} className={editable ? HANDLE : HANDLE_HIDDEN} isConnectable={editable} />
        )}
        <div
          className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-lg ${
            isTrigger ? 'bg-accent text-accent-fg' : 'bg-accent-soft text-accent'
          }`}
        >
          {Icon && <Icon className="h-5 w-5" />}
        </div>
        <div className="min-w-0 flex-1">
          <div className="flex items-center gap-1.5 text-[11px] font-medium uppercase tracking-wide text-muted">
            {def?.label}
            {status && STATUS_DOT[status] && <span className={`h-1.5 w-1.5 rounded-full ${STATUS_DOT[status]}`} />}
            {orphan && <span className="normal-case tracking-normal text-warning">· Not connected</span>}
          </div>
          <div className="truncate text-sm text-text" title={summary}>
            {summary}
          </div>
        </div>
        {issue && !status && !orphan && (
          <span title={issue} className="shrink-0 text-danger">
            <AlertCircle className="h-4 w-4" />
          </span>
        )}
        {branches.map((b, i) => {
          const left = `${50 + (branchDx(branches, i) / NODE_W) * 100}%`
          return (
            <Handle
              key={b.type}
              id={b.type}
              type="source"
              position={Position.Bottom}
              style={{ left }}
              className={editable ? HANDLE : HANDLE_HIDDEN}
              isConnectable={editable}
              title={b.label ? `${b.label} - drag to connect` : 'Drag to connect'}
            />
          )
        })}
      </div>
    </>
  )
})

const AddNode = memo(function AddNode({ data }) {
  return (
    <div style={{ width: ADD_W, height: ADD_H }} className="flex items-center justify-center">
      <Handle id="in" type="target" position={Position.Top} className={HANDLE_HIDDEN} isConnectable={false} />
      <button
        type="button"
        onClick={(e) => {
          e.stopPropagation()
          data.onAdd?.(data.from, data.branch)
        }}
        className="nodrag flex h-8 items-center gap-1.5 rounded-full border border-dashed border-border bg-bg px-3 text-xs text-muted transition-colors hover:border-accent hover:text-accent"
      >
        <Plus className="h-3.5 w-3.5" /> Add step
      </button>
    </div>
  )
})

function BranchEdge({ id, sourceX, sourceY, targetX, targetY, sourcePosition, targetPosition, data, selected }) {
  const [path, labelX, labelY] = getSmoothStepPath({
    sourceX,
    sourceY,
    targetX,
    targetY,
    sourcePosition,
    targetPosition,
    borderRadius: 12,
  })

  const stroke = selected ? 'var(--accent)' : data.taken ? 'var(--accent)' : 'var(--border)'
  const dashed = data.open || data.taken === false

  return (
    <>
      <BaseEdge
        id={id}
        path={path}
        interactionWidth={18}
        style={{
          stroke,
          strokeWidth: data.taken || selected ? 2 : 1.5,
          strokeDasharray: dashed ? '4 4' : undefined,
          opacity: data.taken === false ? 0.5 : 1,
        }}
      />
      {(data.label || data.onAdd || data.onDelete) && (
        <EdgeLabelRenderer>
          <div
            className="nodrag nopan pointer-events-auto absolute flex items-center gap-1"
            style={{ transform: `translate(-50%, -50%) translate(${labelX}px, ${labelY}px)` }}
          >
            {data.label && (
              <span className="rounded-md border border-border bg-surface px-1.5 py-0.5 text-[11px] font-medium text-muted">
                {data.label}
              </span>
            )}
            {data.onAdd && (
              <button
                type="button"
                aria-label="Insert a step here"
                title="Insert a step here"
                onClick={(e) => {
                  e.stopPropagation()
                  data.onAdd(data.from, data.branch)
                }}
                className="flex h-6 w-6 items-center justify-center rounded-full border border-border bg-surface text-muted shadow-sm transition-colors hover:border-accent hover:text-accent"
              >
                <Plus className="h-3.5 w-3.5" />
              </button>
            )}
            {data.onDelete && (
              <button
                type="button"
                aria-label="Remove this connection"
                title="Remove this connection"
                onClick={(e) => {
                  e.stopPropagation()
                  data.onDelete(data.from, data.branch)
                }}
                className="flex h-6 w-6 items-center justify-center rounded-full border border-danger/50 bg-surface text-danger shadow-sm transition-colors hover:bg-danger-soft"
              >
                <X className="h-3.5 w-3.5" />
              </button>
            )}
          </div>
        </EdgeLabelRenderer>
      )}
    </>
  )
}

const NODE_TYPES = { step: StepNode, add: AddNode }
const EDGE_TYPES = { branch: BranchEdge }
