import { useState } from 'react'
import { Link } from 'react-router-dom'
import api from '../lib/api'
import { Button, Field, Input } from '../components/ui'
import { AuthLayout } from './Login'

// Always the same outcome, known address or not: the backend answers 200 for
// both so this page cannot be used to check which emails have accounts.
export default function ForgotPassword() {
  const [email, setEmail] = useState('')
  const [sent, setSent] = useState(false)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  async function submit(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      await api.post('/auth/forgot-password', { email })
      setSent(true)
    } catch (err) {
      setError(
        err.response?.status === 429
          ? 'Too many attempts. Please wait a minute and try again.'
          : err.response?.data?.message || 'Could not send the reset link.'
      )
    } finally {
      setBusy(false)
    }
  }

  if (sent) {
    return (
      <AuthLayout title="Check your inbox" subtitle="If that address has an account, a reset link is on its way">
        <p className="text-sm text-muted">
          The link works for 60 minutes. If nothing arrives, check your spam folder or try again.
        </p>
        <p className="mt-6 text-center text-sm text-muted">
          <Link to="/login" className="font-medium text-accent hover:underline">
            Back to sign in
          </Link>
        </p>
      </AuthLayout>
    )
  }

  return (
    <AuthLayout title="Forgot your password?" subtitle="We will email you a link to choose a new one">
      {error && (
        <div className="mb-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>
      )}
      <form onSubmit={submit} className="space-y-4">
        <Field label="Email">
          <Input type="email" value={email} onChange={(e) => setEmail(e.target.value)} required autoFocus />
        </Field>
        <Button type="submit" className="w-full" disabled={busy}>
          {busy ? 'Sending…' : 'Send reset link'}
        </Button>
      </form>
      <p className="mt-6 text-center text-sm text-muted">
        Remembered it?{' '}
        <Link to="/login" className="font-medium text-accent hover:underline">
          Sign in
        </Link>
      </p>
    </AuthLayout>
  )
}
