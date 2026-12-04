// Automation graph model shared by the canvas, the inspector and the run view.
// The shape is the API's (and Resend's): steps [{key, type, config}] plus
// connections [{from, to, type}]. Everything here is pure - no React.

import {
  Clock,
  GitBranch,
  Hourglass,
  Mail,
  Trash2,
  UserMinus,
  UserPen,
  UserPlus,
  Webhook,
  Zap,
} from 'lucide-react'

// type -> how it looks and which branches leave it. `branches` lists the
// connection types in display order; labels are what the canvas prints.
export const STEP_TYPES = {
  trigger: {
    label: 'Trigger',
    icon: Zap,
    branches: [{ type: 'default' }],
    hidden: true,
  },
  send_email: {
    label: 'Send email',
    icon: Mail,
    group: 'Messages',
    description: 'Send an email to the contact',
    branches: [{ type: 'default' }],
    config: () => ({ from: '', from_name: '', reply_to: '', subject: '', html: '', editor_mode: 'rich' }),
  },
  delay: {
    label: 'Delay',
    icon: Clock,
    group: 'Timing',
    description: 'Wait for a fixed amount of time',
    branches: [{ type: 'default' }],
    config: () => ({ duration: '1 day' }),
  },
  wait_for_event: {
    label: 'Wait for event',
    icon: Hourglass,
    group: 'Timing',
    description: 'Pause until an event arrives, or time out',
    branches: [
      { type: 'event_received', label: 'Received' },
      { type: 'timeout', label: 'Timed out' },
    ],
    config: () => ({ event_name: '', timeout: '3 days', filter_rule: null }),
  },
  condition: {
    label: 'Condition',
    icon: GitBranch,
    group: 'Logic',
    description: 'Branch on event or contact data',
    branches: [
      { type: 'condition_met', label: 'Yes' },
      { type: 'condition_not_met', label: 'No' },
    ],
    config: () => ({ type: 'rule', field: 'event.', operator: 'eq', value: '' }),
  },
  contact_update: {
    label: 'Update contact',
    icon: UserPen,
    group: 'Contacts',
    description: 'Change name, properties or unsubscribe',
    branches: [{ type: 'default' }],
    config: () => ({ properties: {} }),
  },
  add_to_group: {
    label: 'Add to group',
    icon: UserPlus,
    group: 'Contacts',
    description: 'Tag the contact with a group',
    branches: [{ type: 'default' }],
    config: () => ({ group_id: null }),
  },
  remove_from_group: {
    label: 'Remove from group',
    icon: UserMinus,
    group: 'Contacts',
    description: 'Take the contact out of a group',
    branches: [{ type: 'default' }],
    config: () => ({ group_id: null }),
  },
  contact_delete: {
    label: 'Delete contact',
    icon: Trash2,
    group: 'Contacts',
    description: 'Remove the contact - ends the automation',
    branches: [],
    config: () => ({}),
  },
  webhook: {
    label: 'Webhook',
    icon: Webhook,
    group: 'Developers',
    description: 'POST the run data to a URL',
    branches: [{ type: 'default' }],
    config: () => ({ url: '', secret: '', headers: null }),
  },
}

export const PALETTE_GROUPS = ['Messages', 'Timing', 'Logic', 'Contacts', 'Developers']

export const BUILT_IN_EVENTS = {
  'sendscape:contact.created': 'Contact created',
  'sendscape:email.opened': 'Email opened',
  'sendscape:email.clicked': 'Link clicked',
}

export function eventLabel(name) {
  return BUILT_IN_EVENTS[name] || name
}

export const OPERATORS = [
  { value: 'eq', label: 'equals' },
  { value: 'neq', label: 'does not equal' },
  { value: 'contains', label: 'contains' },
  { value: 'starts_with', label: 'starts with' },
  { value: 'ends_with', label: 'ends with' },
  { value: 'gt', label: 'greater than' },
  { value: 'gte', label: 'at least' },
  { value: 'lt', label: 'less than' },
  { value: 'lte', label: 'at most' },
  { value: 'exists', label: 'exists' },
  { value: 'is_empty', label: 'is empty' },
]

export const NO_VALUE_OPS = ['exists', 'is_empty']

export const DURATION_UNITS = ['minutes', 'hours', 'days', 'weeks']

// "3 days" -> {amount: 3, unit: 'days'}; anything else -> null.
export function parseDuration(value) {
  const m = /^\s*(\d+)\s*([a-z]+)\s*$/i.exec(value || '')
  if (!m) return null
  let unit = m[2].toLowerCase()
  if (!unit.endsWith('s')) unit += 's'
  if (unit === 'mins') unit = 'minutes'
  if (unit === 'hrs') unit = 'hours'
  return DURATION_UNITS.includes(unit) ? { amount: Number(m[1]), unit } : null
}

export function formatDuration(amount, unit) {
  const n = Number(amount) || 0
  return `${n} ${n === 1 ? unit.replace(/s$/, '') : unit}`
}

// ---------------------------------------------------------------- summaries

export function opLabel(op) {
  return OPERATORS.find((o) => o.value === op)?.label || op
}

function valueText(v) {
  if (v && typeof v === 'object' && 'var' in v) return v.var
  if (typeof v === 'string') return `"${v}"`
  return String(v)
}

export function ruleSummary(rule) {
  if (!rule) return ''
  if (rule.type === 'and' || rule.type === 'or') {
    const parts = (rule.rules || []).map(ruleSummary).filter(Boolean)
    return parts.join(rule.type === 'and' ? ' and ' : ' or ')
  }
  if (!rule.field || rule.field.endsWith('.')) return ''
  return NO_VALUE_OPS.includes(rule.operator)
    ? `${rule.field} ${opLabel(rule.operator)}`
    : `${rule.field} ${opLabel(rule.operator)} ${valueText(rule.value)}`
}

// One line under the node title. `ctx` = {groups} for names.
export function stepSummary(step, ctx = {}) {
  const c = step.config || {}
  switch (step.type) {
    case 'trigger':
      return c.event_name ? `When ${eventLabel(c.event_name)}` : 'Choose an event'
    case 'send_email':
      return c.subject || 'No subject yet'
    case 'delay':
      return c.duration ? `Wait ${c.duration}` : 'Set a duration'
    case 'wait_for_event':
      return c.event_name
        ? `Until ${eventLabel(c.event_name)}${c.timeout ? ` · up to ${c.timeout}` : ''}`
        : 'Choose an event'
    case 'condition':
      return ruleSummary(c) || 'Add a rule'
    case 'contact_update': {
      const parts = []
      if (c.first_name !== undefined) parts.push('first name')
      if (c.last_name !== undefined) parts.push('last name')
      const props = Object.keys(c.properties || {})
      if (props.length) parts.push(props.join(', '))
      if (c.unsubscribed) parts.push('unsubscribe')
      return parts.length ? `Set ${parts.join(', ')}` : 'Choose fields'
    }
    case 'add_to_group':
    case 'remove_from_group': {
      const g = (ctx.groups || []).find((x) => x.id === c.group_id)
      return g ? g.name : 'Choose a group'
    }
    case 'contact_delete':
      return 'Removes the contact'
    case 'webhook':
      return c.url ? c.url.replace(/^https?:\/\//, '') : 'Add a URL'
    default:
      return ''
  }
}

// ----------------------------------------------------------- graph editing

export function emptyGraph(eventName = '') {
  return {
    steps: [{ key: 'trigger', type: 'trigger', config: { event_name: eventName } }],
    connections: [],
  }
}

export function newKey(type, steps) {
  const base = type.replace(/_/g, '-')
  const taken = new Set(steps.map((s) => s.key))
  let i = 1
  while (taken.has(`${base}-${i}`)) i++
  return `${base}-${i}`
}

function edgeType(c) {
  return c.type || 'default'
}

/**
 * Insert a new step of `type` on the branch (from, branchType). If that branch
 * already leads somewhere, the new step is spliced in and continues to it
 * along its own first branch.
 */
export function insertStep(graph, from, branchType, type) {
  const def = STEP_TYPES[type]
  const key = newKey(type, graph.steps)
  const step = { key, type, config: def.config ? def.config() : {} }
  const existing = graph.connections.find((c) => c.from === from && edgeType(c) === branchType)

  const connections = graph.connections.filter((c) => c !== existing)
  connections.push({ from, to: key, type: branchType })
  if (existing && def.branches.length) {
    connections.push({ from: key, to: existing.to, type: def.branches[0].type })
  }

  return { graph: { steps: [...graph.steps, step], connections }, key }
}

// A new step with no connections - dropped on the canvas, wired up later.
export function addStep(graph, type) {
  const def = STEP_TYPES[type]
  const key = newKey(type, graph.steps)
  return { graph: { ...graph, steps: [...graph.steps, { key, type, config: def.config ? def.config() : {} }] }, key }
}

// Would a connection from -> to close a loop? True when `from` is reachable from `to`.
export function wouldCycle(graph, from, to) {
  if (from === to) return true
  const seen = new Set()
  const stack = [to]
  while (stack.length) {
    const k = stack.pop()
    if (k === from) return true
    if (seen.has(k)) continue
    seen.add(k)
    graph.connections.filter((c) => c.from === k).forEach((c) => stack.push(c.to))
  }
  return false
}

// Why from -> to cannot be wired, or null when it can.
export function connectionProblem(graph, from, branchType, to) {
  const target = graph.steps.find((s) => s.key === to)
  const source = graph.steps.find((s) => s.key === from)
  if (!source || !target) return 'Unknown step.'
  if (target.type === 'trigger') return 'Nothing can lead back into the trigger.'
  if (!(STEP_TYPES[source.type]?.branches || []).some((b) => b.type === branchType)) return 'That step cannot connect onward.'
  if (wouldCycle(graph, from, to)) return 'Connections cannot loop back to an earlier step.'
  return null
}

/**
 * Wire branch (from, branchType) to `to`. A branch leads to one step, so an
 * existing wire on that branch is replaced - dragging a new wire reroutes it.
 */
export function connect(graph, from, branchType, to) {
  if (connectionProblem(graph, from, branchType, to)) return graph
  const connections = graph.connections.filter((c) => !(c.from === from && edgeType(c) === branchType))
  connections.push({ from, to, type: branchType })
  return { ...graph, connections }
}

export function disconnect(graph, from, branchType) {
  return { ...graph, connections: graph.connections.filter((c) => !(c.from === from && edgeType(c) === branchType)) }
}

/**
 * Remove a step. Whatever led into it now leads to its first connected
 * branch; steps on its other branches stay on the canvas, unconnected, so
 * nothing the user built disappears behind their back.
 */
export function removeStep(graph, key) {
  const outgoing = graph.connections.filter((c) => c.from === key)
  const def = STEP_TYPES[graph.steps.find((s) => s.key === key)?.type]
  const order = (def?.branches || []).map((b) => b.type)
  outgoing.sort((a, b) => order.indexOf(edgeType(a)) - order.indexOf(edgeType(b)))
  const keep = outgoing[0]?.to

  const connections = []
  for (const c of graph.connections) {
    if (c.from === key) continue
    if (c.to === key) {
      if (keep) connections.push({ ...c, to: keep })
      continue
    }
    connections.push(c)
  }

  return { steps: graph.steps.filter((s) => s.key !== key), connections }
}

// Steps the trigger cannot reach (drafts in progress - they never run).
export function unreachable(graph) {
  const root = graph.steps.find((s) => s.type === 'trigger')?.key
  const seen = new Set()
  const stack = root ? [root] : []
  while (stack.length) {
    const k = stack.pop()
    if (seen.has(k)) continue
    seen.add(k)
    graph.connections.filter((c) => c.from === k).forEach((c) => stack.push(c.to))
  }
  return new Set(graph.steps.filter((s) => !seen.has(s.key)).map((s) => s.key))
}

export function updateStep(graph, key, config) {
  return { ...graph, steps: graph.steps.map((s) => (s.key === key ? { ...s, config } : s)) }
}

// Last status per step key of a run - feeds the canvas overlay.
export function runStatuses(run) {
  const m = {}
  for (const s of run?.steps || []) m[s.key] = s.status
  return m
}

// Drop steps the trigger can no longer reach, and their connections.
export function prune(graph) {
  const root = graph.steps.find((s) => s.type === 'trigger')?.key
  const seen = new Set()
  const stack = root ? [root] : []
  while (stack.length) {
    const k = stack.pop()
    if (seen.has(k)) continue
    seen.add(k)
    graph.connections.filter((c) => c.from === k).forEach((c) => stack.push(c.to))
  }
  return {
    steps: graph.steps.filter((s) => seen.has(s.key)),
    connections: graph.connections.filter((c) => seen.has(c.from) && seen.has(c.to)),
  }
}

// ------------------------------------------------------------- templates

const email = (subject, html) => ({ from: '', from_name: '', reply_to: '', subject, html, editor_mode: 'rich' })

export const STARTERS = [
  {
    id: 'blank',
    name: 'Start from scratch',
    description: 'A trigger and an empty canvas.',
    graph: () => emptyGraph(''),
  },
  {
    id: 'welcome',
    name: 'Welcome series',
    description: 'Greet new users, then follow up two days later.',
    graph: () => ({
      steps: [
        { key: 'trigger', type: 'trigger', config: { event_name: 'user.created' } },
        { key: 'welcome', type: 'send_email', config: email('Welcome, {{contact.first_name|there}}', '<p>Thanks for signing up! Here is how to get started.</p>') },
        { key: 'wait', type: 'delay', config: { duration: '2 days' } },
        { key: 'tips', type: 'send_email', config: email('A few tips to get more out of it', '<p>Here are three things our best users do in their first week.</p>') },
      ],
      connections: [
        { from: 'trigger', to: 'welcome', type: 'default' },
        { from: 'welcome', to: 'wait', type: 'default' },
        { from: 'wait', to: 'tips', type: 'default' },
      ],
    }),
  },
  {
    id: 'cart',
    name: 'Abandoned checkout',
    description: 'Remind people who started a checkout but did not finish.',
    graph: () => ({
      steps: [
        { key: 'trigger', type: 'trigger', config: { event_name: 'checkout.started' } },
        {
          key: 'wait-paid',
          type: 'wait_for_event',
          config: {
            event_name: 'order.completed',
            timeout: '3 hours',
            filter_rule: { type: 'rule', field: 'event.cart_id', operator: 'eq', value: { var: 'event.cart_id' } },
          },
        },
        { key: 'reminder', type: 'send_email', config: email('You left something behind', '<p>Your cart is still waiting for you.</p>') },
      ],
      connections: [
        { from: 'trigger', to: 'wait-paid', type: 'default' },
        { from: 'wait-paid', to: 'reminder', type: 'timeout' },
      ],
    }),
  },
  {
    id: 'trial',
    name: 'Trial ending',
    description: 'Nudge trial users who have not upgraded before it ends.',
    graph: () => ({
      steps: [
        { key: 'trigger', type: 'trigger', config: { event_name: 'trial.started' } },
        { key: 'wait', type: 'delay', config: { duration: '11 days' } },
        { key: 'paid', type: 'condition', config: { type: 'rule', field: 'contact.plan', operator: 'eq', value: 'paid' } },
        { key: 'reminder', type: 'send_email', config: email('Your trial ends in 3 days', '<p>Upgrade now to keep everything you have set up.</p>') },
      ],
      connections: [
        { from: 'trigger', to: 'wait', type: 'default' },
        { from: 'wait', to: 'paid', type: 'default' },
        { from: 'paid', to: 'reminder', type: 'condition_not_met' },
      ],
    }),
  },
]

export const RUN_PILL = {
  running: { status: 'accepted', label: 'Running' },
  waiting: { status: 'pending', label: 'Waiting' },
  completed: { status: 'delivered', label: 'Completed' },
  failed: { status: 'failed', label: 'Failed' },
  cancelled: { status: 'disabled', label: 'Cancelled' },
}

export const STEP_STATUS_PILL = {
  completed: { status: 'delivered', label: 'Done' },
  waiting: { status: 'pending', label: 'Waiting' },
  failed: { status: 'failed', label: 'Failed' },
  skipped: { status: 'disabled', label: 'Skipped' },
}
