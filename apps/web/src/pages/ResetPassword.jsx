import { useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import api from '../lib/api'
import { Button, Field, PasswordInput } from '../components/ui'
import { AuthLayout } from './Login'

// Landing page for the link in the reset email. Token and email ride in the
// query string; the backend validates both and signs every session out.
export default function ResetPassword() {
  const navigate = useNavigate()
  const [searchParams] = useSearchParams()
  const token = searchParams.get('token') ?? ''
  const email = searchParams.get('email') ?? ''
  const [password, setPassword] = useState('')
  const [confirm, setConfirm] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  const linkOk = token && email

  async function submit(e) {
    e.preventDefault()
    setError('')
    if (password !== confirm) {
      setError('The two passwords do not match.')
      return
    }
    setBusy(true)
    try {
      const { data } = await api.post('/auth/reset-password', {
        token,
        email,
        password,
        password_confirmation: confirm,
      })
      navigate('/login?reset=1', { replace: true, state: { disconnectedAiApps: data.disconnected_ai_apps ?? [] } })
    } catch (err) {
      const errs = err.response?.data?.errors
      setError(
        err.response?.status === 429
          ? 'Too many attempts. Please wait a minute and try again.'
          : errs
            ? Object.values(errs)[0][0]
            : err.response?.data?.message || 'Could not reset the password.'
      )
    } finally {
      setBusy(false)
    }
  }

  if (!linkOk) {
    return (
      <AuthLayout title="This link is incomplete" subtitle="Open the link from the email again, or request a new one">
        <p className="text-center text-sm text-muted">
          <Link to="/forgot-password" className="font-medium text-accent hover:underline">
            Request a new reset link
          </Link>
        </p>
      </AuthLayout>
    )
  }

  return (
    <AuthLayout title="Choose a new password" subtitle={email}>
      {error && (
        <div className="mb-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>
      )}
      <form onSubmit={submit} className="space-y-4">
        <Field label="New password" hint="At least 8 characters">
          <PasswordInput value={password} onChange={(e) => setPassword(e.target.value)} required autoFocus />
        </Field>
        <Field label="Confirm new password">
          <PasswordInput value={confirm} onChange={(e) => setConfirm(e.target.value)} required />
        </Field>
        <Button type="submit" className="w-full" disabled={busy}>
          {busy ? 'Saving…' : 'Reset password'}
        </Button>
      </form>
      <p className="mt-4 text-xs text-muted">
        Every signed-in session on this account will be signed out.
      </p>
    </AuthLayout>
  )
}
