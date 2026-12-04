import { useEffect, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Check, Loader2, X } from 'lucide-react'
import { useAuth } from '../auth/AuthContext'
import api from '../lib/api'
import { AuthLayout } from '../pages/Login'
import { Button, Field } from './ui'

// Blocking gate for an address that has not been proven with the emailed
// 6-digit code. Rendered by Protected INSTEAD of the dashboard -
// the backend 403s every dashboard route (email_unverified)
// until the code is in, so there is nothing behind this to show anyway.
//
// On mount it asks for a code. A fresh signup already has one, and accounts
// that predate codes have none; the server's per-user cooldown makes the call
// a no-op in the first case, so a reload never sends a second email.
export default function VerifyEmailGate() {
  const { user, refreshMe, logout } = useAuth()
  const navigate = useNavigate()
  const [code, setCode] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)
  const [notice, setNotice] = useState(null)
  const [wait, setWait] = useState(0)
  const inputRef = useRef(null)
  const requested = useRef(false)

  async function requestCode() {
    setError(null)
    try {
      const { data } = await api.post('/auth/resend-verification')
      setWait(data.retry_after ?? 0)
      setNotice(data.sent ? `We sent a new code to ${user.email}.` : null)
    } catch (err) {
      if (err.response?.status === 429) setError('Too many requests. Wait a minute and try again.')
      else setError('Could not send a code. Try again in a minute.')
    }
  }

  useEffect(() => {
    inputRef.current?.focus()
    // Strict mode mounts effects twice in dev; one request is enough.
    if (requested.current) return
    requested.current = true
    requestCode()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  useEffect(() => {
    if (wait <= 0) return
    const t = setTimeout(() => setWait((w) => w - 1), 1000)
    return () => clearTimeout(t)
  }, [wait])

  async function submit(value = code) {
    if (value.length !== 6 || busy) return
    setBusy(true)
    setError(null)
    try {
      await api.post('/auth/verify-email', { code: value })
      // Refetch rather than patching the user in place - Protected reads
      // email_verified off the same /auth/me payload as everything else.
      await refreshMe()
    } catch (err) {
      setError(
        err.response?.data?.errors?.code?.[0] ??
          (err.response?.status === 429 ? 'Too many attempts. Wait a minute and try again.' : 'Could not check that code.'),
      )
      setCode('')
      setBusy(false)
      inputRef.current?.focus()
    }
  }

  function onChange(e) {
    const next = e.target.value.replace(/\D/g, '').slice(0, 6)
    setCode(next)
    // Pasting or typing the last digit submits - no extra click for the common case.
    if (next.length === 6) submit(next)
  }

  async function signOut() {
    await logout()
    navigate('/register')
  }

  // Same nebula backdrop and glass card as login/register, so the step right
  // after signing up does not jump to a different look.
  return (
    <AuthLayout
      title="Verify your email"
      subtitle={
        <>
          Enter the 6-digit code we sent to <span className="font-medium text-text">{user?.email}</span>. It works
          for 15 minutes.
        </>
      }
    >
      {error ? (
        <div className="mb-4 flex items-start gap-1.5 rounded-xl bg-danger-soft px-3 py-2 text-sm text-danger">
          <X className="mt-0.5 h-3.5 w-3.5 shrink-0" />
          {error}
        </div>
      ) : (
        notice && <div className="mb-4 rounded-xl bg-success-soft px-3 py-2 text-sm text-success">{notice}</div>
      )}

      <form
        onSubmit={(e) => {
          e.preventDefault()
          submit()
        }}
        className="space-y-5"
      >
        <Field label="Verification code">
          <input
            ref={inputRef}
            value={code}
            onChange={onChange}
            disabled={busy}
            inputMode="numeric"
            autoComplete="one-time-code"
            aria-label="Verification code"
            placeholder="000000"
            className="otp-input w-full border text-center font-mono tracking-[0.5em] text-text placeholder:text-muted/50 focus:outline-none focus:ring-2 focus:ring-accent/40 focus:shadow-glow-sm disabled:cursor-not-allowed disabled:text-muted"
          />
        </Field>

        <Button type="submit" className="w-full" disabled={busy || code.length !== 6}>
          {busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <Check className="h-4 w-4" />}
          {busy ? 'Checking…' : 'Verify and continue'}
        </Button>
      </form>

      <div className="mt-6 flex flex-wrap items-center justify-between gap-2 text-[15px]">
        <button
          type="button"
          onClick={requestCode}
          disabled={wait > 0}
          className="font-medium text-accent hover:underline disabled:cursor-not-allowed disabled:font-normal disabled:text-muted disabled:no-underline"
        >
          {wait > 0 ? `Resend code in ${wait}s` : 'Resend code'}
        </button>
        <button
          type="button"
          onClick={signOut}
          className="text-muted underline underline-offset-4 hover:text-accent"
        >
          Wrong email? Sign out
        </button>
      </div>

      <p className="mt-4 text-center text-sm text-muted">Not in your inbox? Check spam or promotions.</p>
    </AuthLayout>
  )
}
