import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { Mail, Plus, Trash2, UsersRound } from 'lucide-react'
import { useAuth } from '../auth/AuthContext'
import api from '../lib/api'
import { dash } from '../lib/paths'
import { formatDate } from '../lib/dates'
import { isCloud } from '../edition'
import {
  Button,
  Card,
  EmptyState,
  Field,
  Input,
  Modal,
  PageHeader,
  Select,
} from '../components/ui'
import SkeletonGroup, { SkeletonList } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import LoadError from '../components/LoadError'
import StatusPill from '../components/StatusPill'

const ROLE_BLURB = {
  owner: 'Everything, including billing and closing the account.',
  admin: 'Domains, API keys and SMTP credentials, plus everything a member can do.',
  member: 'Contacts, broadcasts and suppressions. Cannot create API keys.',
  viewer: 'Read-only: sending activity, domains and deliverability. No contacts.',
}

export default function Team() {
  const { user, account, can } = useAuth()
  const [data, setData] = useState(null)
  const [inviteOpen, setInviteOpen] = useState(false)
  const [removing, setRemoving] = useState(null)
  const [error, setError] = useState('')
  const [loadError, setLoadError] = useState(null)
  const gate = useSkeletonGate(!!data)

  function load() {
    setLoadError(null)
    api
      .get('/team')
      .then((r) => setData(r.data.data))
      .catch(setLoadError)
  }

  useEffect(load, [])

  async function act(fn, failure) {
    setError('')
    try {
      await fn()
      load()
    } catch (err) {
      setError(err.response?.data?.message || failure)
    }
  }

  if (loadError && !data) return <LoadError error={loadError} onRetry={load} />

  if (!gate.ready) {
    return gate.showSkeleton ? (
      <SkeletonGroup>
        <SkeletonList rows={3} />
      </SkeletonGroup>
    ) : null
  }

  const manage = can('team.manage')
  const full = data.seats.used >= data.seats.limit

  return (
    <div>
      <PageHeader
        title="Team"
        description={`${data.seats.used} of ${data.seats.limit} ${
          data.seats.limit === 1 ? 'seat' : 'seats'
        } used. Everyone here works on ${account?.name ?? 'this account'}.`}
        action={
          manage && (
            <Button onClick={() => setInviteOpen(true)} disabled={full}>
              <Plus className="h-4 w-4" /> Invite
            </Button>
          )
        }
      />

      {error && (
        <div className="mb-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>
      )}

      {manage && full && (
        <div className="mb-4 rounded-lg bg-warning-soft px-3 py-2 text-sm text-warning">
          {isCloud ? (
            <>
              Every seat is taken. Remove someone, or{' '}
              <Link to={dash(account, '/billing')} className="underline">
                upgrade
              </Link>{' '}
              to invite more people.
            </>
          ) : (
            'Every seat is taken. Remove someone, or ask your administrator to raise the seat limit.'
          )}
        </div>
      )}

      <Card className="divide-y divide-border">
        {data.members.map((m) => (
          <div key={m.id} className="flex items-center justify-between gap-4 px-5 py-4">
            <div className="flex min-w-0 items-center gap-3">
              {m.user.avatar ? (
                <img src={m.user.avatar} alt="" className="h-8 w-8 rounded-full object-cover" />
              ) : (
                <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-surface-2 text-xs font-semibold text-text">
                  {m.user.name?.[0]?.toUpperCase() || '?'}
                </div>
              )}
              <div className="min-w-0">
                <div className="flex flex-wrap items-center gap-2 text-sm font-medium text-text">
                  {m.user.name}
                  {m.is_you && (
                    <span className="rounded-full bg-accent-soft px-2 py-0.5 text-xs font-medium text-accent">
                      You
                    </span>
                  )}
                </div>
                <div className="truncate text-xs text-muted">{m.user.email}</div>
              </div>
            </div>

            <div className="flex shrink-0 items-center gap-2">
              {/* Roles are not states: no STYLES key, so every role gets the neutral tone. */}
              <StatusPill status={`role-${m.role}`} label={m.role} />

              {/* The owner seat is immortal while the account lives, and
                  nobody may change their own role. */}
              {manage && m.role !== 'owner' && !m.is_you && (
                <Select
                  value={m.role}
                  className="h-8 w-auto"
                  onChange={(e) =>
                    act(
                      () => api.patch(`/team/members/${m.id}`, { role: e.target.value }),
                      'Could not change that role.'
                    )
                  }
                >
                  {data.assignable_roles.map((r) => (
                    <option key={r} value={r}>
                      {r}
                    </option>
                  ))}
                </Select>
              )}

              {m.role !== 'owner' && (manage || m.is_you) && (
                <button
                  onClick={() => setRemoving(m)}
                  className="text-muted hover:text-danger"
                  aria-label={m.is_you ? 'Leave this account' : 'Remove'}
                >
                  <Trash2 className="h-4 w-4" />
                </button>
              )}
            </div>
          </div>
        ))}
      </Card>

      <h2 className="mb-3 mt-8 text-sm font-semibold text-text">Pending invitations</h2>

      {data.invitations.length === 0 ? (
        <EmptyState
          icon={Mail}
          title="No pending invitations"
          description={
            manage
              ? 'Invite someone and their invitation will appear here until they accept.'
              : 'Nobody has been invited to this account.'
          }
        />
      ) : (
        <Card className="divide-y divide-border">
          {data.invitations.map((i) => (
            <div key={i.id} className="flex items-center justify-between gap-4 px-5 py-4">
              <div className="min-w-0">
                <div className="truncate text-sm font-medium text-text">{i.email}</div>
                <div className="text-xs text-muted">
                  {i.role} ·{' '}
                  {i.expired ? 'Expired' : `Expires ${formatDate(i.expires_at)}`}
                </div>
              </div>
              {manage && (
                <div className="flex shrink-0 gap-2">
                  <Button
                    variant="ghost"
                    size="sm"
                    onClick={() =>
                      act(
                        () => api.post(`/team/invitations/${i.id}/resend`),
                        'Could not resend that invitation.'
                      )
                    }
                  >
                    Resend
                  </Button>
                  <Button
                    variant="ghost"
                    size="sm"
                    onClick={() =>
                      act(
                        () => api.delete(`/team/invitations/${i.id}`),
                        'Could not revoke that invitation.'
                      )
                    }
                  >
                    Revoke
                  </Button>
                </div>
              )}
            </div>
          ))}
        </Card>
      )}

      <InviteModal
        open={inviteOpen}
        roles={data.assignable_roles}
        onClose={() => setInviteOpen(false)}
        onInvited={() => {
          setInviteOpen(false)
          load()
        }}
      />

      <RemoveMemberModal
        member={removing}
        accountName={account?.name}
        profileHref={dash(account, '/api-keys')}
        onClose={() => setRemoving(null)}
        onConfirm={async () => {
          const m = removing
          setRemoving(null)
          await act(async () => {
            const { data: res } = await api.delete(`/team/members/${m.id}`)
            // Leaving means this account is no longer ours to look at.
            if (res.left) window.location.assign(dash(user))
          }, 'Could not remove that member.')
        }}
      />
    </div>
  )
}

function InviteModal({ open, roles, onClose, onInvited }) {
  const [email, setEmail] = useState('')
  const [role, setRole] = useState(roles[0] ?? 'viewer')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    if (!open) return
    setEmail('')
    setRole(roles[0] ?? 'viewer')
    setError('')
  }, [open, roles])

  async function submit(e) {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      await api.post('/team/invitations', { email, role })
      onInvited()
    } catch (err) {
      setError(
        err.response?.data?.errors?.email?.[0] ||
          err.response?.data?.message ||
          'Could not send that invitation.'
      )
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={open} onClose={busy ? undefined : onClose} title="Invite someone">
      {error && (
        <div className="mb-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>
      )}

      <form onSubmit={submit} className="space-y-4">
        <Field label="Email" hint="The invitation only works for this address.">
          <Input
            type="email"
            value={email}
            onChange={(e) => setEmail(e.target.value)}
            required
            autoFocus
          />
        </Field>

        <Field label="Role" hint={ROLE_BLURB[role]}>
          <Select value={role} onChange={(e) => setRole(e.target.value)}>
            {roles.map((r) => (
              <option key={r} value={r}>
                {r}
              </option>
            ))}
          </Select>
        </Field>

        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button type="submit" disabled={busy || !email.trim()}>
            {busy ? 'Sending…' : 'Send invitation'}
          </Button>
        </div>
      </form>
    </Modal>
  )
}

function RemoveMemberModal({ member, accountName, profileHref, onClose, onConfirm }) {
  if (!member) return null

  const leaving = member.is_you

  return (
    <Modal
      open
      onClose={onClose}
      title={leaving ? 'Leave this account?' : `Remove ${member.user.name}?`}
    >
      <p className="mb-4 text-sm text-muted">
        {leaving ? (
          <>
            You will lose access to {accountName ?? 'this account'} immediately. Your own account
            is not affected.
          </>
        ) : (
          <>
            {member.user.name} loses access to {accountName ?? 'this account'} on their next
            request.
          </>
        )}
      </p>

      {!leaving && (
        <p className="mb-4 text-sm text-muted">
          Any{' '}
          <Link to={profileHref} className="text-accent hover:underline">
            API keys or SMTP credentials
          </Link>{' '}
          they created stay active - they belong to the account, not to them. Revoke those
          separately if you need to.
        </p>
      )}

      <div className="flex justify-end gap-2">
        <Button variant="outline" onClick={onClose}>
          Cancel
        </Button>
        <Button variant="danger" onClick={onConfirm}>
          {leaving ? 'Leave' : 'Remove'}
        </Button>
      </div>
    </Modal>
  )
}
