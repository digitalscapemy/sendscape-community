import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import api from '../../lib/api'
import { Button, Card, Checkbox, Field, Input, Modal, PasswordInput, Select } from '../../components/ui'
import { SUSPENSION_CATEGORIES } from '../../lib/suspensionCategories'
import { formatDate } from '../../lib/dates'

// Operator account controls on the superadmin user page: rename, password,
// suspend, delete + ban. Every action is audited server-side and shows on the
// customer's own activity feed as "Sendscape support".

function ErrorBox({ error }) {
  if (!error) return null
  return <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>
}

const messageOf = (err, fallback) => err.response?.data?.message || fallback

export function ProfileCard({ user, onSaved }) {
  const [name, setName] = useState(user.name)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [saved, setSaved] = useState(false)

  async function save(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      await api.patch(`/superadmin/users/${user.id}`, { name })
      setSaved(true)
      setTimeout(() => setSaved(false), 1500)
      onSaved()
    } catch (err) {
      setError(messageOf(err, 'Could not rename the user.'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card className="p-5">
      <h3 className="mb-4 text-sm font-medium text-text">Profile</h3>
      <ErrorBox error={error} />
      <form onSubmit={save} className="space-y-3">
        <Field label="Name">
          <Input value={name} onChange={(e) => setName(e.target.value)} maxLength={255} required />
        </Field>
        <Field label="Email" hint="Email addresses cannot be changed.">
          <Input value={user.email} disabled readOnly />
        </Field>
        <Button type="submit" disabled={busy || !name.trim() || name.trim() === user.name}>
          {saved ? 'Saved' : busy ? 'Saving...' : 'Save name'}
        </Button>
      </form>
    </Card>
  )
}

export function PasswordCard({ user }) {
  const [open, setOpen] = useState(false)
  const [password, setPassword] = useState('')
  const [confirm, setConfirm] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')

  function close() {
    setOpen(false)
    setPassword('')
    setConfirm('')
    setError('')
  }

  async function setNew(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      await api.put(`/superadmin/users/${user.id}/password`, {
        password,
        password_confirmation: confirm,
      })
      close()
      setNotice('Password changed. All of their sessions were signed out and they were emailed.')
    } catch (err) {
      setError(messageOf(err, 'Could not set the password.'))
    } finally {
      setBusy(false)
    }
  }

  async function sendLink() {
    setError('')
    setNotice('')
    setBusy(true)
    try {
      await api.post(`/superadmin/users/${user.id}/password-reset`)
      setNotice(`Reset link sent to ${user.email}.`)
    } catch (err) {
      setError(messageOf(err, 'Could not send the reset link.'))
    } finally {
      setBusy(false)
    }
  }

  const mismatch = confirm !== '' && password !== confirm

  return (
    <Card className="p-5">
      <h3 className="mb-2 text-sm font-medium text-text">Password</h3>
      <p className="mb-4 text-sm text-muted">
        Send the customer a reset link, or set a new password yourself. Either way every dashboard session
        is signed out.
      </p>
      {!open && <ErrorBox error={error} />}
      {notice && <div className="mb-3 rounded-lg bg-success-soft px-3 py-2 text-sm text-success">{notice}</div>}
      <div className="flex flex-wrap gap-2">
        <Button variant="secondary" disabled={busy} onClick={sendLink}>
          Send reset link
        </Button>
        <Button variant="outline" onClick={() => setOpen(true)}>
          Set new password
        </Button>
      </div>

      <Modal open={open} onClose={close} title={`New password for ${user.email}`}>
        <ErrorBox error={error} />
        <form onSubmit={setNew} className="space-y-4">
          <Field label="New password" hint="At least 8 characters.">
            <PasswordInput
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              minLength={8}
              autoComplete="new-password"
              required
            />
          </Field>
          <Field label="Confirm password">
            <PasswordInput
              value={confirm}
              onChange={(e) => setConfirm(e.target.value)}
              autoComplete="new-password"
              required
            />
          </Field>
          {mismatch && <p className="text-xs text-danger">Passwords do not match.</p>}
          <div className="flex justify-end gap-2">
            <Button type="button" variant="ghost" onClick={close}>
              Cancel
            </Button>
            <Button type="submit" disabled={busy || password.length < 8 || password !== confirm}>
              {busy ? 'Saving...' : 'Set password'}
            </Button>
          </div>
        </form>
      </Modal>
    </Card>
  )
}

export function SuspendCard({ user, onChanged }) {
  const [open, setOpen] = useState(false)
  const [reason, setReason] = useState('')
  const [category, setCategory] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const suspended = !!user.suspended_at

  async function suspend(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      await api.post(`/superadmin/users/${user.id}/suspend`, { reason, category })
      setOpen(false)
      setReason('')
      setCategory('')
      onChanged()
    } catch (err) {
      setError(messageOf(err, 'Could not suspend the account.'))
    } finally {
      setBusy(false)
    }
  }

  async function unsuspend() {
    setError('')
    setBusy(true)
    try {
      await api.post(`/superadmin/users/${user.id}/unsuspend`)
      onChanged()
    } catch (err) {
      setError(messageOf(err, 'Could not lift the suspension.'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card className="p-5">
      <h3 className="mb-2 text-sm font-medium text-text">Account access</h3>
      <p className="mb-4 text-sm text-muted">
        {suspended
          ? `Suspended on ${formatDate(user.suspended_at)}. They cannot sign in, use the API or SMTP, or send.`
          : 'Suspending locks the customer out completely - sign-in, dashboard, API keys and SMTP - and signs out every session. Their data is kept.'}
      </p>
      {!open && <ErrorBox error={error} />}
      {suspended ? (
        <Button variant="secondary" disabled={busy} onClick={unsuspend}>
          {busy ? 'Lifting...' : 'Lift suspension'}
        </Button>
      ) : (
        <Button variant="danger" onClick={() => setOpen(true)}>
          Suspend account
        </Button>
      )}

      <Modal open={open} onClose={() => setOpen(false)} title={`Suspend ${user.email}?`}>
        <ErrorBox error={error} />
        <form onSubmit={suspend} className="space-y-4">
          <Field
            label="Category"
            hint="Picks the explanation and fix steps the customer sees. Phishing, spam and fraud also block the account's domains if they are released later."
          >
            <Select value={category} onChange={(e) => setCategory(e.target.value)} required>
              <option value="" disabled>
                Choose a category
              </option>
              {SUSPENSION_CATEGORIES.map((c) => (
                <option key={c.value} value={c.value}>
                  {c.label}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Reason" hint="Shown to the customer on their activity log.">
            <Input
              value={reason}
              onChange={(e) => setReason(e.target.value)}
              placeholder="e.g. terms of service violation"
              required
              maxLength={255}
            />
          </Field>
          <div className="flex justify-end gap-2">
            <Button type="button" variant="ghost" onClick={() => setOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" variant="danger" disabled={busy || !reason.trim() || !category}>
              {busy ? 'Suspending...' : 'Suspend account'}
            </Button>
          </div>
        </form>
      </Modal>
    </Card>
  )
}

export function DangerZoneCard({ user }) {
  const navigate = useNavigate()
  const [open, setOpen] = useState(false)
  const [confirmEmail, setConfirmEmail] = useState('')
  const [ban, setBan] = useState(false)
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  const matches = confirmEmail.trim().toLowerCase() === user.email.toLowerCase()

  function close() {
    setOpen(false)
    setConfirmEmail('')
    setBan(false)
    setReason('')
    setError('')
  }

  async function destroy(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      await api.delete(`/superadmin/users/${user.id}`, {
        data: { confirm_email: confirmEmail, ban, reason: reason || null },
      })
      navigate('/superadmin/users', { replace: true })
    } catch (err) {
      setError(messageOf(err, 'Could not delete the account.'))
      setBusy(false)
    }
  }

  return (
    <Card className="border-danger/40 p-5">
      <h3 className="mb-2 text-sm font-medium text-danger">Danger zone</h3>
      <p className="mb-4 text-sm text-muted">
        Permanently delete this account: domains, API keys, SMTP credentials, contacts and send history.
        Paid invoices are kept. This cannot be undone.
      </p>
      <Button variant="danger" onClick={() => setOpen(true)}>
        Delete account
      </Button>

      <Modal open={open} onClose={close} title="Delete this account?">
        <ErrorBox error={error} />
        <form onSubmit={destroy} className="space-y-4">
          <p className="text-sm text-muted">
            Type <span className="font-mono text-text">{user.email}</span> to confirm.
          </p>
          <Input
            value={confirmEmail}
            onChange={(e) => setConfirmEmail(e.target.value)}
            placeholder={user.email}
            autoComplete="off"
            required
          />
          <Checkbox
            checked={ban}
            onChange={(e) => setBan(e.target.checked)}
            label="Permanently ban this email address - it can never be used to create an account again (including +tag variants). You can lift the ban later from Bans."
          />
          <Field label="Reason" hint="Kept in the operator audit log and the ban list.">
            <Input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} />
          </Field>
          <div className="flex justify-end gap-2">
            <Button type="button" variant="ghost" onClick={close}>
              Cancel
            </Button>
            <Button type="submit" variant="danger" disabled={busy || !matches}>
              {busy ? 'Deleting...' : ban ? 'Delete and ban' : 'Delete account'}
            </Button>
          </div>
        </form>
      </Modal>
    </Card>
  )
}
