import { useEffect, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { AnimatePresence, motion } from 'framer-motion'
import { Check, ChevronsUpDown, LogOut, UserRound } from 'lucide-react'
import { useAuth } from '../auth/AuthContext'
import { dash } from '../lib/paths'

// Sidebar-bottom user row that opens a small popover with My Profile / Log out.
// Shared by AppShell and SuperadminShell; My Profile always lives on the
// customer dashboard, at /user/profile.
export default function UserMenu({ onNavigate }) {
  const { user, account, accounts, logout, switchAccount } = useAuth()
  const navigate = useNavigate()
  const [open, setOpen] = useState(false)
  const rootRef = useRef(null)

  useEffect(() => {
    if (!open) return
    function onMouseDown(e) {
      if (!rootRef.current?.contains(e.target)) setOpen(false)
    }
    function onKeyDown(e) {
      if (e.key === 'Escape') setOpen(false)
    }
    document.addEventListener('mousedown', onMouseDown)
    document.addEventListener('keydown', onKeyDown)
    return () => {
      document.removeEventListener('mousedown', onMouseDown)
      document.removeEventListener('keydown', onKeyDown)
    }
  }, [open])

  function goToProfile() {
    setOpen(false)
    onNavigate?.()
    // The acting account, not the person: every other nav link is built from
    // `account`, and using `user` here made viewing your own profile silently
    // switch you out of the team account you were working in.
    navigate(dash(account ?? user, '/profile'))
  }

  // Act as another account. The selection is remembered per tab, so a reload
  // lands on the same account rather than the personal one.
  async function choose(a) {
    setOpen(false)
    onNavigate?.()
    if (a.id === account?.id) return
    await switchAccount(a.is_you ? null : a.id)
    navigate(dash(a))
  }

  async function handleLogout() {
    setOpen(false)
    await logout()
    navigate('/login')
  }

  return (
    <div ref={rootRef} className="relative">
      <AnimatePresence>
        {open && (
          <motion.div
            initial={{ opacity: 0, y: 6, scale: 0.98 }}
            animate={{ opacity: 1, y: 0, scale: 1 }}
            exit={{ opacity: 0, y: 6, scale: 0.98 }}
            transition={{ duration: 0.12 }}
            className="absolute inset-x-0 bottom-full mb-2 rounded-xl border border-border bg-surface p-1 shadow-lg"
          >
            {accounts.length > 1 && (
              <>
                <div className="px-3 pb-1 pt-2 text-xs font-medium text-muted">Accounts</div>
                {accounts.map((a) => (
                  <button
                    key={a.id}
                    onClick={() => choose(a)}
                    className="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-sm text-muted hover:bg-surface-2 hover:text-text"
                  >
                    <span className="min-w-0 flex-1 truncate text-left">
                      {a.name}
                      <span className="ml-1.5 text-xs text-muted">{a.role}</span>
                    </span>
                    {a.id === account?.id && (
                      <Check className="h-4 w-4 shrink-0 text-accent" />
                    )}
                  </button>
                ))}
                <div className="my-1 h-px bg-border" />
              </>
            )}

            <button
              onClick={goToProfile}
              className="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-sm text-muted hover:bg-surface-2 hover:text-text"
            >
              <UserRound className="h-4 w-4" />
              Profile &amp; security
            </button>
            <button
              onClick={handleLogout}
              className="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-sm text-muted hover:bg-surface-2 hover:text-danger"
            >
              <LogOut className="h-4 w-4" />
              Log out
            </button>
          </motion.div>
        )}
      </AnimatePresence>

      <button
        onClick={() => setOpen((v) => !v)}
        aria-haspopup="menu"
        aria-expanded={open}
        className={`flex w-full items-center gap-3 rounded-lg px-2 py-1.5 text-left transition-colors hover:bg-surface-2 ${
          open ? 'bg-surface-2' : ''
        }`}
      >
        {user?.avatar ? (
          <img src={user.avatar} alt="" className="h-8 w-8 rounded-full object-cover" />
        ) : (
          <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-surface-2 text-xs font-semibold text-text">
            {user?.name?.[0]?.toUpperCase() || 'U'}
          </div>
        )}
        <div className="min-w-0 flex-1">
          {/* The account is the headline: when someone is acting on a team
              account, the name they see must be that account's, not theirs. */}
          <div className="truncate text-sm font-medium text-text">
            {account?.name ?? user?.name}
          </div>
          <div className="truncate text-xs text-muted">{user?.email}</div>
        </div>
        <ChevronsUpDown className="h-4 w-4 shrink-0 text-muted" />
      </button>
    </div>
  )
}
