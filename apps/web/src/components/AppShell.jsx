import { NavLink } from 'react-router-dom'
import {
  HlOverview,
  HlMail,
  HlGlobe,
  HlKey,
  HlContacts,
  HlBroadcast,
  HlFlow,
  HlGear,
  HlShieldCheck,
} from './NavIcons'
import { useAuth } from '../auth/AuthContext'
import PolicyNotice from './PolicyNotice'
import Shell from './Shell'
import { dash, dashboardBase } from '../lib/paths'
import { edition, withExtras } from '../edition'
import { visibleTabs } from '../lib/sections'

// Sub-paths only. The dashboard base comes from lib/paths, which is not known
// until render - AppShell prefixes them below.
//
// `ability` hides an entry the current role cannot use. It is presentation
// only: every one of these routes is gated server-side too, so hiding a link
// is a courtesy, never the boundary.
//
// `section` entries stand for several pages shown as tabs (lib/sections.js):
// the entry links to the first tab this role can see, stays highlighted on
// any of them, and disappears when it can see none.
const NAV = [
  { to: '', label: 'Overview', icon: HlOverview, end: true },
  { section: 'logs', label: 'Logs', icon: HlMail },
  { to: '/broadcasts', label: 'Broadcasts', icon: HlBroadcast },
  { section: 'automations', label: 'Automations', icon: HlFlow },
  { section: 'audience', label: 'Audience', icon: HlContacts },
  { divider: true },
  { to: '/domains', label: 'Domains', icon: HlGlobe },
  { section: 'developers', label: 'Developers', icon: HlKey },
  { section: 'health', label: 'Account health', icon: HlShieldCheck },
  { divider: true },
  { section: 'settings', label: 'Settings', icon: HlGear },
]

// Customer dashboard: the shared Shell plus the plan widget and, for
// operators, a link into the superadmin area.
export default function AppShell() {
  const { user, account, can } = useAuth()

  // The base is the ACCOUNT being acted on, which for a solo user is
  // themselves and for a member is whoever invited them.
  const base = dashboardBase(account ?? user)
  // Suspended: limited mode shows only Account health (and its Appeals tab).
  const all = withExtras(NAV, edition.dashboardNav)
  const source = user?.is_suspended && !user?.is_superadmin ? all.filter((i) => i.section === 'health') : all
  const nav = source.flatMap((item) => {
    if (item.divider) return [item]
    if (!item.section) {
      return !item.ability || can(item.ability) ? [{ ...item, to: `${base}${item.to}` }] : []
    }
    const paths = visibleTabs(item.section, can).map((t) => `${base}${t.to.split('?')[0]}`)
    return paths.length ? [{ ...item, to: paths[0], match: paths }] : []
  })

  return (
    <Shell
      nav={nav}
      layoutId="nav-active-pill"
      sidebarWidget={user?.is_suspended || !edition.SidebarWidget ? null : <edition.SidebarWidget key={account?.id ?? user?.id} />}
      contentKey={String(account?.id ?? user?.id ?? '')}
      notice={
        user?.is_suspended ? null : (
          <>
            {/* Announced policy changes, until someone on the account confirms them. */}
            <PolicyNotice key={`policy-${account?.id ?? user?.id}`} />
            {edition.DashboardNotice && <edition.DashboardNotice key={account?.id ?? user?.id} />}
          </>
        )
      }
      navExtra={
        user?.is_superadmin ? (
          <NavLink
            to="/superadmin"
            className="group mt-2 flex items-center gap-3 rounded-lg border-t border-border px-3 pb-2 pt-4 text-sm text-muted hover:text-text"
          >
            <HlShieldCheck className="h-5 w-5" />
            Superadmin
          </NavLink>
        ) : null
      }
    />
  )
}
