import { useEffect, useMemo, useRef, useState } from 'react'
import { useAuth } from '../auth/AuthContext'
import { edition, withExtras } from '../edition'
import { dashboardBase } from '../lib/paths'
import { useNavigate } from 'react-router-dom'
import { AnimatePresence, motion } from 'framer-motion'
import {
  LayoutDashboard,
  Mail,
  Globe,
  KeyRound,
  Server,
  ShieldBan,
  Users,
  Megaphone,
  Workflow,
  Radio,
  Settings,
  BookOpen,
  Plus,
  Search,
  UserRound,
  SlidersHorizontal,
  History,
  Sparkles,
  Inbox,
} from 'lucide-react'

// Client-side navigation palette (Ctrl/Cmd-K). Static command list - there is
// no search API; this is quick keyboard nav, not full-text search.
// Sub-paths; prefixed with the user's dashboard base at render.
const COMMANDS = [
  { label: 'Overview', to: '', icon: LayoutDashboard },
  { label: 'Email Logs', to: '/emails', icon: Mail },
  { label: 'Received emails', to: '/received', icon: Inbox },
  { label: 'Broadcasts', to: '/broadcasts', icon: Megaphone },
  { label: 'New broadcast', to: '/broadcasts/new', icon: Plus },
  { label: 'Automations', to: '/automations', icon: Workflow },
  { label: 'Events', to: '/events', icon: Radio },
  { label: 'Domains', to: '/domains', icon: Globe },
  { label: 'API Keys', to: '/api-keys', icon: KeyRound },
  { label: 'SMTP Credentials', to: '/smtp', icon: Server },
  { label: 'AI Assistants (MCP)', to: '/ai', icon: Sparkles },
  { label: 'Suppressions', to: '/suppressions', icon: ShieldBan },
  { label: 'Contacts', to: '/contacts', icon: Users },
  { label: 'Settings', to: '/settings', icon: Settings },
  // /profile is only reachable from the sidebar user menu, so the palette is
  // the main way anyone hunting for these actually finds them.
  { label: 'My Profile', to: '/profile', icon: UserRound },
  { label: 'Change password', to: '/profile#password', icon: KeyRound },
  { label: 'Display preferences', to: '/profile#preferences', icon: SlidersHorizontal },
  { label: 'Security activity', to: '/settings?tab=activity', icon: History },
  { label: 'Add a domain', to: '/domains', icon: Plus },
  { label: 'Create an API key', to: '/api-keys', icon: Plus },
  { label: 'View docs', to: '/docs', icon: BookOpen, newTab: true },
]

export default function CommandPalette({ open, onClose }) {
  const { user } = useAuth()
  const base = dashboardBase(user)
  const navigate = useNavigate()
  const [query, setQuery] = useState('')
  const [active, setActive] = useState(0)
  const inputRef = useRef(null)

  const results = useMemo(() => {
    const q = query.trim().toLowerCase()
    const all = withExtras(COMMANDS, edition.commands)
    return q ? all.filter((c) => c.label.toLowerCase().includes(q)) : all
  }, [query])

  useEffect(() => {
    if (open) {
      setQuery('')
      setActive(0)
      // Focus after the panel mounts.
      setTimeout(() => inputRef.current?.focus(), 0)
    }
  }, [open])

  useEffect(() => setActive(0), [query])

  function run(cmd) {
    onClose()
    if (cmd.newTab) {
      // Absolute, public paths (docs) - not dashboard sub-paths.
      window.open(cmd.to, '_blank', 'noopener')
    } else {
      // Prefixed with the dashboard base, as the COMMANDS comment says. Without
      // it every entry lands on the "*" catch-all, which bounces to the
      // dashboard root and silently loses the destination.
      navigate(`${base}${cmd.to}`)
    }
  }

  function onKeyDown(e) {
    if (e.key === 'ArrowDown') {
      e.preventDefault()
      setActive((a) => Math.min(a + 1, results.length - 1))
    } else if (e.key === 'ArrowUp') {
      e.preventDefault()
      setActive((a) => Math.max(a - 1, 0))
    } else if (e.key === 'Enter' && results[active]) {
      e.preventDefault()
      run(results[active])
    } else if (e.key === 'Escape') {
      onClose()
    }
  }

  return (
    <AnimatePresence>
      {open && (
        <div className="fixed inset-0 z-50 flex items-start justify-center p-4 pt-[15vh]">
          <div className="absolute inset-0 bg-black/40" onClick={onClose} />
          <motion.div
            initial={{ opacity: 0, scale: 0.97, y: -8 }}
            animate={{ opacity: 1, scale: 1, y: 0 }}
            exit={{ opacity: 0, scale: 0.97, y: -8 }}
            transition={{ duration: 0.12 }}
            className="relative z-10 w-full max-w-md overflow-hidden rounded-xl border border-border bg-surface shadow-xl"
          >
            <div className="flex items-center gap-2 border-b border-border px-3">
              <Search className="h-4 w-4 shrink-0 text-muted" />
              <input
                ref={inputRef}
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                onKeyDown={onKeyDown}
                placeholder="Where to?"
                className="h-11 w-full bg-transparent text-sm text-text placeholder:text-muted focus:outline-none"
              />
              <kbd className="rounded border border-border px-1.5 py-0.5 text-[10px] text-muted">Esc</kbd>
            </div>
            <ul className="max-h-72 overflow-y-auto p-1.5">
              {results.length === 0 && (
                <li className="px-3 py-6 text-center text-sm text-muted">No matches.</li>
              )}
              {results.map((cmd, i) => (
                <li key={cmd.label}>
                  <button
                    onMouseEnter={() => setActive(i)}
                    onClick={() => run(cmd)}
                    className={`flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-sm ${
                      i === active ? 'bg-accent-soft text-text' : 'text-muted'
                    }`}
                  >
                    <cmd.icon className="h-4 w-4 shrink-0" />
                    {cmd.label}
                  </button>
                </li>
              ))}
            </ul>
          </motion.div>
        </div>
      )}
    </AnimatePresence>
  )
}
