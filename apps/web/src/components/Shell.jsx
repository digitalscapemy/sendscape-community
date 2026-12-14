import { Suspense, useEffect, useState } from 'react'
import { Link, NavLink, Outlet, useLocation } from 'react-router-dom'
import { motion } from 'framer-motion'
import { Menu, Search } from 'lucide-react'
import ThemeToggle from './ThemeToggle'
import UserMenu from './UserMenu'
import PendingInvitations from './PendingInvitations'
import SendingNotice from './SendingNotice'
import Logo from './Logo'
import CommandPalette from './CommandPalette'
import SidebarSpace from './SidebarSpace'
import ErrorBoundary from './ErrorBoundary'
import SkeletonGroup, { SkeletonList, SkeletonPageHeader } from './Skeleton'

// THE dashboard shell, shared by the customer and superadmin areas so both
// always look and behave identically. Anything area-specific comes in via
// props: nav items, the badge next to the logo, and the widget block that
// sits above the user menu (plan widget / back link).

const spring = { type: 'spring', stiffness: 500, damping: 35 }

// Animated nav item: a shared-layout active pill that slides between items,
// plus a subtle hover fill, content nudge, and the icon's own move. Restrained, not flashy.
// `match` (sidebar sections) widens "active" to any of those paths, so the
// pill stays put while you move between a section's tabs.
// `count` (optional) shows a number pill on the right - e.g. open appeals.
function NavItem({ to, label, icon: Icon, end, match, count, layoutId, onNavigate }) {
  const { pathname } = useLocation()
  const inSection = match?.some((p) => pathname === p || pathname.startsWith(`${p}/`))
  return (
    <NavLink to={to} end={end} onClick={onNavigate} className="group relative block rounded-lg">
      {({ isActive: own }) => {
        const isActive = match ? inSection : own
        return (
          <>
            {isActive ? (
              <motion.span
                layoutId={layoutId}
                transition={spring}
                className="absolute inset-0 rounded-lg bg-accent-soft"
              />
            ) : (
              <span className="absolute inset-0 rounded-lg bg-surface-2 opacity-0 transition-opacity duration-150 group-hover:opacity-100" />
            )}
            <motion.div
              whileHover={{ x: 3 }}
              transition={spring}
              className={`relative z-10 flex items-center gap-3 px-3 py-2.5 text-sm ${
                isActive ? 'font-medium text-text' : 'text-muted group-hover:text-text'
              }`}
            >
              <Icon className="h-5 w-5" />
              <span className="flex-1">{label}</span>
              {count > 0 && (
                <span
                  className="min-w-5 rounded-full bg-danger px-1.5 py-0.5 text-center text-[11px] font-semibold leading-none text-white tabular-nums"
                  aria-label={`${count} waiting`}
                >
                  {count > 99 ? '99+' : count}
                </span>
              )}
            </motion.div>
          </>
        )
      }}
    </NavLink>
  )
}

export default function Shell({ nav, layoutId, badge, navExtra, sidebarWidget, notice = null, contentKey = '' }) {
  const [open, setOpen] = useState(false)
  const [paletteOpen, setPaletteOpen] = useState(false)
  const { pathname } = useLocation()

  // Ctrl/Cmd-K opens the palette anywhere in the dashboard.
  useEffect(() => {
    function onKey(e) {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault()
        setPaletteOpen((v) => !v)
      }
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [])

  return (
    // h-dvh + overflow-hidden makes the shell exactly the (dynamic) viewport and
    // the only scroller is <main> below. Without the clip, the tall inner
    // scroller inflates the document's scrollable overflow (html/body are
    // height:100% with overflow:visible), so the whole page could be dragged up
    // past its content on mobile, revealing an empty band of the canvas colour.
    // h-dvh (not h-full/100vh) tracks the collapsing mobile toolbar so there is
    // no gap; bg-bg paints var(--bg) so any transient gap/overscroll shows the
    // active theme's page colour, not a hardcoded dark. Fixed descendants (the
    // sidebar drawer, command palette) are not clipped - the shell has no
    // transform, so it is not their containing block.
    <div className="flex h-dvh overflow-hidden bg-canvas">
      {/* Sidebar: data-theme="dark" pins it to dark tokens in BOTH app themes -
          it's a permanently dark branded panel (partner's design decision). */}
      <aside
        data-theme="dark"
        className={`${
          open ? 'translate-x-0' : '-translate-x-full'
        } sidebar-panel fixed inset-y-0 left-0 z-40 flex w-72 flex-col border-r border-border-glass transition-transform md:translate-x-0`}
      >
        <SidebarSpace />

        <div className="relative z-10 flex h-14 shrink-0 items-center gap-2 px-5">
          <Link to="/" aria-label="Sendscape home">
            <Logo className="h-[22px] w-auto text-text" />
          </Link>
          {badge}
        </div>

        {/* min-h-0 + overflow: on short viewports (e.g. 1366x768) the nav scrolls
            instead of the whole column squashing the logo/widget/user rows. */}
        <nav className="relative z-10 min-h-0 flex-1 space-y-0.5 overflow-y-auto px-3 py-2">
          {nav.map((item, i) =>
            item.divider ? (
              <div key={`divider-${i}`} role="separator" className="mx-3 !my-3 border-t border-border" />
            ) : (
              <NavItem key={item.to} {...item} layoutId={layoutId} onNavigate={() => setOpen(false)} />
            ),
          )}
          {/* Click-through wrappers close the mobile drawer on navigation. */}
          {navExtra && <div onClick={() => setOpen(false)}>{navExtra}</div>}
        </nav>

        {sidebarWidget && <div className="shrink-0" onClick={() => setOpen(false)}>{sidebarWidget}</div>}

        <div className="relative z-10 shrink-0 border-t border-border-glass p-3">
          <UserMenu onNavigate={() => setOpen(false)} />
        </div>
      </aside>

      {open && <div className="fixed inset-0 z-30 bg-black/40 md:hidden" onClick={() => setOpen(false)} />}

      {/* Main */}
      <div className="relative flex min-w-0 flex-1 flex-col md:pl-72">
        <header className="flex h-14 items-center justify-between gap-3 border-b border-border-glass bg-surface-glass px-4 md:px-6">
          <div className="flex items-center gap-2 md:hidden">
            <button className="text-muted" onClick={() => setOpen(true)}>
              <Menu className="h-5 w-5" />
            </button>
            <Link to="/" aria-label="Sendscape home">
              <Logo className="h-5 w-auto text-text" />
            </Link>
          </div>
          <button
            onClick={() => setPaletteOpen(true)}
            className="hidden h-9 w-full max-w-xs items-center gap-2 rounded-lg border border-border bg-bg/60 px-3 text-sm text-muted transition-colors hover:border-accent/40 sm:flex"
          >
            <Search className="h-4 w-4" />
            <span className="flex-1 text-left">Search anything...</span>
            <kbd className="rounded border border-border px-1.5 py-0.5 font-mono text-[10px]">⌘K</kbd>
          </button>
          <div className="flex items-center gap-4">
            <Link to="/docs" target="_blank" rel="noopener" className="text-sm text-muted hover:text-text">
              Docs
            </Link>
            <ThemeToggle />
          </div>
        </header>
        <main className="flex-1 overflow-y-auto px-4 pt-4 md:px-6 md:pt-8">
          {/* min-h-full + the bottom padding living HERE, not on <main>: a
              scroll container's own padding-bottom is not applied past content
              that overflows it, so page-length content used to end flush
              against the viewport edge. As the scrolled box's own padding it
              is always part of scrollHeight, in every browser.
              min-h-full (not h-full) lets the box grow with tall content while
              still giving short pages a full-viewport height to size against,
              which the Overview uses (xl:flex-1) to fit without scrolling.
              Asserted in the scroll check for /user/emails.
              A page marked data-fit-viewport (Email Logs) caps the box at
              h-full on md+ instead, so its own inner list scrolls and the
              header, filters and pagination stay on screen. */}
          <div className="flex min-h-full flex-col pb-4 md:pb-8 md:has-[[data-fit-viewport]]:h-full">
            {/* Invitations addressed to this person, on every dashboard page:
                the email may have been lost, and joining must stay a
                deliberate act rather than something that happens on signup. */}
            <PendingInvitations />
            {/* Pause (and when it lifts) or probation, on every page. */}
            <SendingNotice />
            {/* Edition notice (Cloud: mail held for brand verification). */}
            {notice}
            {/* Keyed by route: a page that throws while rendering shows the
                fallback, and navigating anywhere else recovers on its own. */}
            {/* contentKey: AppShell passes the account id, so switching
                accounts remounts the page instead of showing the previous
                account's data on the same route. */}
            <ErrorBoundary key={`${contentKey}:${pathname}`}>
              {/* Dashboard pages are lazy-loaded chunks (App.jsx). Suspending
                  here keeps the sidebar and topbar on screen while one loads. */}
              <Suspense
                fallback={
                  <SkeletonGroup>
                    <SkeletonPageHeader />
                    <SkeletonList />
                  </SkeletonGroup>
                }
              >
                <Outlet />
              </Suspense>
            </ErrorBoundary>
          </div>
        </main>
      </div>

      <CommandPalette open={paletteOpen} onClose={() => setPaletteOpen(false)} />
    </div>
  )
}
