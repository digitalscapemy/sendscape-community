import { NavLink } from 'react-router-dom'
import { ArrowLeft } from 'lucide-react'
import { HlOverview, HlContacts, HlMail, HlBroadcast, HlChart, HlGear, HlShieldCheck, HlTicket } from './NavIcons'
import Shell from './Shell'
import { dash } from '../lib/paths'
import { sectionTabs } from '../lib/sections'
import { edition, withExtras } from '../edition'
import { useAuth } from '../auth/AuthContext'

const SUPERADMIN_BASE = '/superadmin'

// Grouped like the customer sidebar: each `section` is one entry whose pages
// show as tabs (lib/sections.js 'sa.*', SectionLayout in App.jsx).
const GROUPS = [
  { to: '', label: 'Overview', icon: HlOverview, end: true },
  { section: 'sa.analytics', label: 'Analytics', icon: HlChart },
  { section: 'sa.users', label: 'Users', icon: HlContacts },
  { section: 'sa.trust', label: 'Trust & Safety', icon: HlShieldCheck },
  { divider: true },
  { to: '/emails', label: 'Send Log', icon: HlMail },
  { to: '/broadcasts', label: 'Broadcasts', icon: HlBroadcast },
  { section: 'sa.deliverability', label: 'Deliverability', icon: HlShieldCheck },
  { section: 'sa.messaging', label: 'Messaging', icon: HlTicket },
  { divider: true },
  { section: 'sa.settings', label: 'Settings', icon: HlGear },
]

// Built on first render, after the edition has registered its entries.
function buildNav() {
  return withExtras(GROUPS, edition.superadminNav).flatMap((item) => {
    if (item.divider) return [item]
    if (!item.section) return [{ ...item, to: `${SUPERADMIN_BASE}${item.to}` }]
    const paths = sectionTabs(item.section).map((t) => `${SUPERADMIN_BASE}${t.to}`)
    return paths.length ? [{ ...item, to: paths[0], match: paths }] : []
  })
}
let NAV = null

// Operator panel: the same shared Shell, distinguished only by the warning
// badge, its own nav, and a back link where the customer plan widget sits.
export default function SuperadminShell() {
  const { user } = useAuth()

  return (
    <Shell
      nav={(NAV ??= buildNav())}
      layoutId="superadmin-nav-active-pill"
      badge={
        <span className="rounded-md bg-warning-soft px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-warning">
          Superadmin
        </span>
      }
      sidebarWidget={
        <NavLink
          to={dash(user)}
          className="relative z-10 mx-3 mb-1 flex items-center gap-3 rounded-lg px-3 py-2 text-sm text-muted hover:bg-surface-2 hover:text-text"
        >
          <ArrowLeft className="h-4 w-4" />
          Back to dashboard
        </NavLink>
      }
    />
  )
}
