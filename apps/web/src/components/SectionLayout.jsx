import { Link, Outlet, useLocation } from 'react-router-dom'
import { useAuth } from '../auth/AuthContext'
import { dashboardBase } from '../lib/paths'
import { isTabActive, visibleTabs } from '../lib/sections'

// Layout route for a sidebar section (lib/sections.js): the tab row, then the
// page. Pages are untouched and keep their own header and actions.
// flex + md:flex-1 passes the full height through for pages that fill <main>.
// `base` overrides the dashboard base (the superadmin panel passes /superadmin).
export default function SectionLayout({ section, base: baseOverride }) {
  const { user, account, can } = useAuth()
  const location = useLocation()
  const base = baseOverride ?? dashboardBase(account ?? user)
  const tabs = visibleTabs(section, can).map((t) => ({ ...t, to: `${base}${t.to}` }))

  return (
    <div className="flex flex-col md:min-h-0 md:flex-1">
      {/* One tab is no choice at all - skip the row. */}
      {tabs.length > 1 && (
        <nav className="-mx-1 mb-5 flex shrink-0 gap-1.5 overflow-x-auto px-1 pb-1">
          {tabs.map((t) => {
            const active = isTabActive(t, tabs, location)
            return (
              <Link
                key={t.to}
                to={t.to}
                aria-current={active ? 'page' : undefined}
                className={`flex h-8 shrink-0 items-center rounded-lg px-3 text-sm whitespace-nowrap transition-colors ${
                  active ? 'bg-accent-soft font-medium text-accent' : 'text-muted hover:bg-surface hover:text-text'
                }`}
              >
                {t.label}
              </Link>
            )
          })}
        </nav>
      )}
      <Outlet />
    </div>
  )
}
