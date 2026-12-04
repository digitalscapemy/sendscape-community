import { useState } from 'react'
import api from '../lib/api'
import { setAuthToken } from '../lib/api'
import { Button, Field, Input } from './ui'

// The second half of a 2FA sign-in.
//
// The challenge id lives in component state only - never localStorage. It is
// good for five minutes, and a stale one recovered on a later visit is a
// confusing dead end rather than a convenience.
//
// Shared by the password form and the Google callback, so the two can never
// drift on what a valid code looks like.
export default function TwoFactorChallengeForm({ challenge, onSignedIn, onCancel }) {
  const [code, setCode] = useState('')
  const [recovery, setRecovery] = useState(false)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  async function submit(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      const { data } = await api.post('/auth/two-factor-challenge', {
        challenge,
        code: code.trim(),
      })
      setAuthToken(data.token)
      onSignedIn(data)
    } catch (err) {
      setError(
        err.response?.data?.errors?.code?.[0] ||
          err.response?.data?.message ||
          'That code is not valid.'
      )
      setCode('')
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} className="space-y-4">
      {error && (
        <div className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>
      )}

      <Field
        label={recovery ? 'Recovery code' : 'Authentication code'}
        hint={
          recovery
            ? 'One of the codes you saved when you turned two-factor on. Each works once.'
            : 'The six-digit code from your authenticator app.'
        }
      >
        <Input
          value={code}
          onChange={(e) => setCode(e.target.value)}
          autoFocus
          required
          autoComplete="one-time-code"
          // A recovery code is 21 characters and not numeric, so the numeric
          // keypad and the length cap have to come off with it.
          inputMode={recovery ? 'text' : 'numeric'}
          pattern={recovery ? undefined : '[0-9]*'}
          maxLength={recovery ? 21 : 6}
          placeholder={recovery ? 'xxxxxxxxxx-xxxxxxxxxx' : '000000'}
        />
      </Field>

      <Button type="submit" className="w-full" disabled={busy || !code.trim()}>
        {busy ? 'Verifying…' : 'Verify'}
      </Button>

      <div className="flex items-center justify-between text-xs">
        <button
          type="button"
          onClick={() => {
            setRecovery((r) => !r)
            setCode('')
            setError('')
          }}
          className="text-accent hover:underline"
        >
          {recovery ? 'Use your authenticator app' : 'Use a recovery code instead'}
        </button>

        {onCancel && (
          <button type="button" onClick={onCancel} className="text-muted hover:text-text">
            Back
          </button>
        )}
      </div>
    </form>
  )
}
