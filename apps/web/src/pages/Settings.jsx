import { useEffect, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { History, Trash2 } from 'lucide-react'
import { useAuth } from '../auth/AuthContext'
import api from '../lib/api'
import { dash } from '../lib/paths'
import { formatDateTimeShort } from '../lib/dates'
import {
  Button,
  Card,
  EmptyState,
  Field,
  Input,
  Modal,
  PageHeader,
  PasswordInput,
} from '../components/ui'
import SkeletonGroup, { SkeletonTable } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import LoadError from '../components/LoadError'
import Toggle from '../components/Toggle'
import { EVENT_LABELS } from '../lib/securityEvents'
import usePerPage from '../lib/usePerPage'
import Pager from '../components/Pager'
import TableCard, { STICKY_HEAD, ViewportPage } from '../components/TableCard'

// Account-level settings. Anything about the PERSON - name,
// password, display preferences - deliberately lives on the profile page
// instead; this page is the account and its history.
//
// Tabs are URL-backed rather than local state (the Credits.jsx pattern) for
// two reasons: the activity feed is a paginated table that would otherwise
// push the Danger zone below twenty rows and a pager, making the most
// destructive control on the site the hardest to reach; and a "new sign-in"
// email has to be able to deep-link straight at it.
// The tab row itself is the Settings section's (lib/sections.js); this page
// only picks the content.
const TABS = [
  { key: 'general', label: 'General' },
  { key: 'activity', label: 'Activity' },
]

export default function Settings() {
  const [params] = useSearchParams()

  // Unknown ?tab= values fall back rather than rendering nothing - this URL
  // gets hand-typed and pasted into support tickets.
  const requested = params.get('tab')
  const tab = TABS.some((t) => t.key === requested) ? requested : 'general'

  // Only the activity feed is a listing: that tab fills the viewport on md+
  // and scrolls inside its table; General stays an ordinary scrolling page.
  const Root = tab === 'activity' ? ViewportPage : 'div'

  return (
    <Root>
      <PageHeader title="Settings" />

      {tab === 'activity' ? <ActivityTab /> : <GeneralTab />}
    </Root>
  )
}

function GeneralTab() {
  const { user, account } = useAuth()

  return (
    <div className="space-y-8">
      <Section
        title="Email notifications"
        description="Which emails Sendscape sends you about this account."
      >
        <NotificationsCard />
      </Section>

      <Section title="Your profile">
        <Card className="px-5 py-4">
          <p className="text-sm text-muted">
            Your name, password and display preferences are on{' '}
            <Link to={dash(account ?? user, '/profile')} className="text-accent hover:underline">
              My Profile
            </Link>
            .
          </p>
        </Card>
      </Section>

      <Section title="Danger zone">
        <DeleteAccountCard />
      </Section>
    </div>
  )
}

// The security ledger. Platform-operator actions on this account appear here
// too, attributed to Sendscape support rather than to a named person - hiding
// that an operator paused your account would be the wrong default for
// something called a security log.
function ActivityTab() {
  const [page, setPage] = useState(null)
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('securityEvents', 25)
  const [loadError, setLoadError] = useState(null)
  const gate = useSkeletonGate(!!page)

  function load() {
    setLoadError(null)
    api
      .get('/settings/security-events', { params: { page: pageNum, per_page: perPage } })
      .then((r) => setPage(r.data))
      .catch(setLoadError)
  }
  useEffect(load, [pageNum, perPage])

  if (loadError && !page) return <LoadError error={loadError} onRetry={load} title="Could not load your activity" />

  if (!gate.ready) {
    return gate.showSkeleton ? (
      <SkeletonGroup>
        <SkeletonTable cols={3} rows={6} />
      </SkeletonGroup>
    ) : null
  }

  if (page.data.length === 0) {
    return (
      <EmptyState
        icon={History}
        title="Nothing here yet"
        description="Sign-ins, password changes and credential activity on this account will show up here."
      />
    )
  }

  return (
    <>
      <TableCard>
        <table className="w-full text-sm">
          <thead className={STICKY_HEAD}>
            <tr className="border-b border-border text-left text-xs text-muted">
              <th className="px-5 py-2.5 font-medium">Event</th>
              <th className="hidden px-5 py-2.5 font-medium sm:table-cell">From</th>
              <th className="px-5 py-2.5 font-medium">When</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-border">
            {page.data.map((e) => (
              <tr key={e.id}>
                <td className="px-5 py-3">
                  <div className="font-medium text-text">{EVENT_LABELS[e.event] ?? e.event}</div>
                  {e.actor_type === 'superadmin' && (
                    <div className="text-xs text-muted">By Sendscape support</div>
                  )}
                </td>
                {/* Raw user agent in the title attribute, for support. */}
                <td className="hidden px-5 py-3 text-muted sm:table-cell" title={e.user_agent || ''}>
                  {e.ip_address || '—'}
                </td>
                <td className="px-5 py-3 text-muted">{formatDateTimeShort(e.created_at)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </TableCard>

      <Pager
        page={page}
        perPage={perPage}
        onPerPage={(v) => { setPerPage(v); setPageNum(1) }}
        onPage={setPageNum}
        noun={['event', 'events']}
      />
    </>
  )
}

function Section({ title, description, children }) {
  return (
    <section className="grid gap-4 md:grid-cols-[220px_1fr] md:gap-10">
      <div>
        <h2 className="text-sm font-semibold text-text">{title}</h2>
        {description && <p className="mt-1 text-sm leading-relaxed text-muted">{description}</p>}
      </div>
      <div className="min-w-0">{children}</div>
    </section>
  )
}

// Preferences ride along on every auth response, so this renders from the
// cached user with no fetch - which is also why there is no skeleton here.
const NOTIFICATION_ROWS = [
  {
    key: 'operational',
    label: 'Operational alerts',
    description:
      'Quota warnings, domain verification results, deliverability problems, and finished broadcasts.',
  },
  {
    key: 'security',
    label: 'Security alerts',
    // There is no column for this one - the server rejects an attempt to
    // toggle it, and this row is the honest rendering of that.
    locked: true,
    badge: 'Always on',
    description: 'Password changes, new sign-ins, and API key or SMTP credential activity.',
  },
  {
    key: 'product_news',
    label: 'Product updates',
    description:
      'Occasional product news and deliverability tips from Sendscape. Unsubscribe any time.',
  },
  {
    key: 'policy_updates',
    label: 'Policy updates',
    description:
      'An email when our Terms or other policies change. Turn it off and we show the change in your dashboard instead, where you confirm you have read it.',
  },
  {
    key: 'usage_digest',
    label: 'Monthly usage report',
    description:
      'A summary of your sending, delivery rate, and quota at the end of each billing month.',
  },
]

function NotificationsCard() {
  const { user, setUser } = useAuth()
  const [prefs, setPrefs] = useState(user.notifications)
  const [busy, setBusy] = useState('')

  async function toggle(key, next) {
    const before = prefs
    setBusy(key)
    setPrefs({ ...prefs, [key]: next }) // optimistic; revert on failure
    try {
      const { data } = await api.patch('/settings/notifications', { key, enabled: next })
      setPrefs(data.data.notifications)
      setUser(data.data)
    } catch {
      setPrefs(before)
    } finally {
      setBusy('')
    }
  }

  return (
    <Card className="divide-y divide-border">
      {NOTIFICATION_ROWS.map((row) => (
        <div key={row.key} className="px-5 py-4">
          <div className="flex items-start justify-between gap-4">
            <div className="min-w-0">
              <div className="flex flex-wrap items-center gap-2 text-sm font-medium text-text">
                {row.label}
                {row.badge && (
                  <span className="rounded-full bg-surface-2 px-2 py-0.5 text-xs font-medium text-muted">
                    {row.badge}
                  </span>
                )}
              </div>
              <p className="mt-1 max-w-[52ch] text-xs text-muted">{row.description}</p>
            </div>
            <Toggle
              checked={!!prefs?.[row.key]}
              disabled={row.locked || busy === row.key}
              onChange={(next) => toggle(row.key, next)}
            />
          </div>
        </div>
      ))}

      <p className="px-5 py-3 text-xs text-muted">
        Billing notices and security alerts are always sent, and a warning that sending has been
        paused always reaches you.
      </p>
    </Card>
  )
}

function DeleteAccountCard() {
  const { user, logout } = useAuth()
  const navigate = useNavigate()
  const [open, setOpen] = useState(false)
  const [confirmText, setConfirmText] = useState('')
  const [password, setPassword] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  // Same gesture as the domain delete: type the thing you're destroying.
  const matches = confirmText.trim().toLowerCase() === user.email.toLowerCase()

  function close() {
    if (busy) return
    setOpen(false)
    setConfirmText('')
    setPassword('')
    setError('')
  }

  async function remove() {
    setError('')
    setBusy(true)
    try {
      const payload = { confirmation: confirmText.trim() }
      if (user.has_password) payload.current_password = password
      await api.delete('/settings/account', { data: payload })
      // Leave the protected tree BEFORE clearing auth. logout() nulls the user,
      // and Protected would otherwise redirect to /login mid-render - which
      // reads as "log back in" to someone who just closed their account.
      navigate('/', { replace: true })
      // Tolerates its own request 401ing, which it now will: the purge took
      // our token with it. Clears the token and the cached overview either way.
      await logout()
    } catch (err) {
      setError(err.response?.data?.message || 'Something went wrong. Try again.')
      setBusy(false)
    }
  }

  return (
    <>
      <Card className="border-danger/40 bg-danger-soft/40 p-5">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <h3 className="text-sm font-semibold text-text">Delete account</h3>
            <p className="mt-1 text-sm text-muted">
              Permanently deletes your account, domains, API keys and SMTP credentials. Anything
              still sending with them stops immediately. This can&apos;t be undone.
            </p>
          </div>
          <Button variant="danger" className="shrink-0" onClick={() => setOpen(true)}>
            <Trash2 className="h-4 w-4" /> Delete
          </Button>
        </div>
      </Card>

      <Modal open={open} onClose={close} title="Delete your account?">
        <p className="mb-4 text-sm text-muted">
          This deletes <span className="font-mono text-text">{user.email}</span> along with your
          domains, API keys and SMTP credentials. Sending stops immediately and there&apos;s no
          undo. Paid invoices are kept for our records. To confirm, type your email address below.
        </p>

        {error && (
          <div className="mb-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>
        )}

        <div className="space-y-4">
          <Field hint={`Type ${user.email} to confirm`}>
            <Input
              value={confirmText}
              onChange={(e) => setConfirmText(e.target.value)}
              placeholder={user.email}
              autoFocus
            />
          </Field>

          {user.has_password && (
            <Field label="Current password">
              <PasswordInput
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                placeholder="••••••••"
                autoComplete="current-password"
              />
            </Field>
          )}
        </div>

        <div className="mt-5 flex justify-end gap-2">
          <Button variant="outline" onClick={close} disabled={busy}>
            Cancel
          </Button>
          <Button variant="danger" onClick={remove} disabled={busy || !matches}>
            {busy ? 'Deleting…' : 'Delete account'}
          </Button>
        </div>
      </Modal>
    </>
  )
}
