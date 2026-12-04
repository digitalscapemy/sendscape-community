import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { UsersRound, X } from 'lucide-react'
import { useAuth } from '../auth/AuthContext'
import api from '../lib/api'
import { Button } from './ui'

// Invitations addressed to this person, surfaced in the dashboard.
//
// This exists because an invited address that later registers normally is
// deliberately NOT auto-accepted - a stranger could pre-invite an address and
// have their account silently appear in the new user's switcher. It also
// covers the ordinary "I lost the email" case.
export default function PendingInvitations() {
  const { pendingInvitations, refreshMe, switchAccount } = useAuth()
  const navigate = useNavigate()
  const [busy, setBusy] = useState(null)
  const [dismissed, setDismissed] = useState([])

  const shown = (pendingInvitations ?? []).filter((i) => !dismissed.includes(i.id))

  if (shown.length === 0) return null

  async function accept(invite) {
    setBusy(invite.id)
    try {
      await api.post(`/invitations/${invite.id}/accept`)
      await switchAccount(invite.account.id)
      navigate('/user')
    } finally {
      setBusy(null)
    }
  }

  async function decline(invite) {
    setBusy(invite.id)
    try {
      await api.delete(`/invitations/${invite.id}`)
      await refreshMe()
    } finally {
      setBusy(null)
    }
  }

  return (
    <div className="mb-6 space-y-2">
      {shown.map((invite) => (
        <div
          key={invite.id}
          className="flex flex-col gap-3 rounded-lg border border-border bg-surface px-4 py-3 sm:flex-row sm:items-center sm:justify-between"
        >
          <div className="flex min-w-0 items-center gap-3">
            <UsersRound className="h-4 w-4 shrink-0 text-muted" />
            <p className="min-w-0 text-sm text-text">
              <span className="font-medium">{invite.account?.name}</span> invited you to join as a{' '}
              {invite.role}.
            </p>
          </div>

          <div className="flex shrink-0 items-center gap-2">
            <Button size="sm" onClick={() => accept(invite)} disabled={busy === invite.id}>
              {busy === invite.id ? 'Joining…' : 'Accept'}
            </Button>
            <Button
              size="sm"
              variant="ghost"
              onClick={() => decline(invite)}
              disabled={busy === invite.id}
            >
              Decline
            </Button>
            <button
              onClick={() => setDismissed((d) => [...d, invite.id])}
              className="text-muted hover:text-text"
              aria-label="Dismiss"
            >
              <X className="h-4 w-4" />
            </button>
          </div>
        </div>
      ))}
    </div>
  )
}
