// Sidebar sections: one sidebar entry, several pages shown as tabs above the
// page. Every page keeps its own URL - the docs, emails and the Cmd-K palette
// deep-link into them - so a section is purely a grouping, never a route.
//
// Sub-paths; prefixed with the dashboard base at render. `ability` hides a
// tab the role cannot use (presentation only - the server gates every route).
// A `to` with a query string is a tab inside one page (Settings' activity).
import { edition } from '../edition'

const CORE_SECTIONS = {
  logs: [
    { to: '/emails', label: 'Sent' },
    { to: '/received', label: 'Received', ability: 'inbound.read' },
  ],
  // Events sit with automations: they are what start and resume them.
  automations: [
    { to: '/automations', label: 'Automations' },
    { to: '/events', label: 'Events' },
  ],
  audience: [
    { to: '/contacts', label: 'Contacts', ability: 'contacts.read' },
    { to: '/suppressions', label: 'Suppressions' },
  ],
  developers: [
    { to: '/api-keys', label: 'API Keys', ability: 'keys.read' },
    { to: '/smtp', label: 'SMTP', ability: 'keys.read' },
    { to: '/webhooks', label: 'Webhooks', ability: 'webhooks.read' },
    { to: '/ai', label: 'MCP' },
  ],
  // Account health and appeals - also the whole dashboard in limited mode.
  health: [
    { to: '/health', label: 'Account health' },
    { to: '/appeals', label: 'Appeals' },
  ],
  settings: [
    { to: '/settings', label: 'General' },
    { to: '/settings?tab=activity', label: 'Activity' },
    { to: '/team', label: 'Team', ability: 'team.read' },
  ],

  // Superadmin panel (base /superadmin, passed to SectionLayout).
  'sa.analytics': [
    { to: '/metrics', label: 'Email metrics' },
  ],
  // Appeals has its own sidebar entry (with the open count), not a tab here.
  'sa.trust': [
    { to: '/policies', label: 'Policies' },
    { to: '/fast-lane', label: 'Fast lane' },
  ],
  'sa.users': [
    { to: '/users', label: 'Users' },
    { to: '/bans', label: 'Bans' },
    { to: '/email-domains', label: 'Email domains' },
  ],
  'sa.deliverability': [
    { to: '/suppressions', label: 'Suppressions' },
    { to: '/bulk-sends', label: 'Bulk sends' },
    { to: '/blocked-domains', label: 'Blocked domains' },
    { to: '/domain-cleanup', label: 'Domain cleanup' },
    { to: '/regions', label: 'Regions' },
    { to: '/ses-accounts', label: 'SES accounts' },
  ],
  'sa.messaging': [
    { to: '/announcements', label: 'Announcements' },
    { to: '/email-templates', label: 'Email templates' },
  ],
  'sa.settings': [
    { to: '/integrations', label: 'Integrations' },
    { to: '/api-tokens', label: 'API tokens' },
  ],
}

// Core tabs plus the edition's ({ at, ...tab }: `at` = position, else last).
// Built on first use, after the edition module has finished loading.
let merged = null
function sections() {
  if (merged) return merged
  merged = {}
  for (const key of new Set([...Object.keys(CORE_SECTIONS), ...Object.keys(edition.sections)])) {
    const tabs = [...(CORE_SECTIONS[key] ?? [])]
    for (const { at, ...tab } of edition.sections[key] ?? []) {
      tabs.splice(at ?? tabs.length, 0, tab)
    }
    merged[key] = tabs
  }
  return merged
}

export function sectionTabs(section) {
  return sections()[section] ?? []
}

export function visibleTabs(section, can) {
  return sectionTabs(section).filter((t) => !t.ability || can(t.ability))
}

// Is `tab` (already prefixed with the base) the one on screen? A plain path
// owns the page only when no sibling tab claims the same path by query.
export function isTabActive(tab, tabs, { pathname, search }) {
  const [path, query] = tab.to.split('?')
  if (pathname !== path && !pathname.startsWith(`${path}/`)) return false
  if (query) return new URLSearchParams(search).toString().includes(query)
  return !tabs.some((t) => t !== tab && t.to.startsWith(`${path}?`) && isTabActive(t, tabs, { pathname, search }))
}
