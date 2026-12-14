import { useEffect, useRef, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { AlertCircle, Camera, CheckCircle2, Lock, ShieldCheck, ShieldOff, Trash2 } from 'lucide-react'
import { useAuth } from '../auth/AuthContext'
import { dash } from '../lib/paths'
import api from '../lib/api'
import { resizeAvatar } from '../lib/resizeAvatar'
import {
  Button,
  Card,
  Field,
  Input,
  Modal,
  PageHeader,
  PasswordInput,
  Select,
  Spinner,
} from '../components/ui'
import StatusPill from '../components/StatusPill'
import CopyableMono from '../components/CopyableMono'
import ThemeToggle from '../components/ThemeToggle'
import SkeletonGroup, { SkeletonList } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import { formatDateTimeShort } from '../lib/dates'

// Account profile, reached from the sidebar user menu (not the nav list).
// Layout: each section is a two-column row (label rail on the left, card on
// the right) that stacks on mobile. Actions live in a card footer with inline
// feedback, so forms never show floating banners.
export default function MyProfile() {
  const { user } = useAuth()

  return (
    <div>
      <PageHeader title="My Profile" />
      <div className="space-y-8">
        <Section
          title="Profile"
          description="Your name is shown in the dashboard. Email is your login and can't be changed."
        >
          <ProfileCard />
        </Section>

        <div className="h-px bg-border" />

        <Section
          title={user.has_password ? 'Password' : 'Set a password'}
          description={
            user.has_password
              ? 'Changing your password signs out your other dashboard sessions.'
              : 'You signed in with Google or GitHub. Set a password to also log in with email.'
          }
        >
          <PasswordCard />
        </Section>

        <div className="h-px bg-border" />

        <Section
          title="Two-factor authentication"
          description="A second step at sign-in, so a stolen password is not enough on its own."
        >
          <TwoFactorCard />
        </Section>

        <div className="h-px bg-border" />

        <Section
          title="Devices &amp; sessions"
          description="Where you are signed in to the dashboard. Revoking takes effect on that device's next request."
        >
          <SessionsCard />
        </Section>

        <div className="h-px bg-border" />

        <Section
          title="Preferences"
          description="How dates and times are shown to you across the dashboard."
        >
          <PreferencesCard />
        </Section>
      </div>
    </div>
  )
}

function Section({ title, description, children }) {
  return (
    <section className="grid gap-4 md:grid-cols-[220px_1fr] md:gap-10">
      <div>
        <h2 className="text-sm font-semibold text-text">{title}</h2>
        <p className="mt-1 text-sm leading-relaxed text-muted">{description}</p>
      </div>
      <div className="min-w-0">{children}</div>
    </section>
  )
}

function CardFooter({ error, success, children }) {
  return (
    <div className="flex items-center justify-between gap-4 rounded-b-xl border-t border-border bg-surface-2/50 px-5 py-3">
      <div className="min-w-0 text-sm">
        {error && (
          <p className="flex items-center gap-1.5 text-danger">
            <AlertCircle className="h-4 w-4 shrink-0" />
            <span className="truncate">{error}</span>
          </p>
        )}
        {!error && success && (
          <p className="flex items-center gap-1.5 text-success">
            <CheckCircle2 className="h-4 w-4 shrink-0" />
            <span className="truncate">{success}</span>
          </p>
        )}
      </div>
      <div className="shrink-0">{children}</div>
    </div>
  )
}

/**
 * Shown after a password change or "sign out other sessions": those also cut
 * off every AI assistant (MCP) connection, and the person has to reconnect
 * them, so say so plainly and name the apps.
 */
function AiDisconnectedNotice({ apps }) {
  if (!apps?.length) return null
  return (
    <div className="flex items-start gap-2.5 rounded-lg bg-warning-soft px-4 py-3 text-sm text-warning">
      <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" />
      <p>
        Your AI assistant connections were disconnected: <strong>{apps.join(', ')}</strong>. Connect them again
        from{' '}
        <Link to={dash(null, '/ai')} className="font-medium underline">
          AI assistants
        </Link>{' '}
        to keep using them. API keys and SMTP credentials are not affected.
      </p>
    </div>
  )
}

function ProfileCard() {
  const { user, account, setUser } = useAuth()
  const fileRef = useRef(null)
  const [name, setName] = useState(user.name)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')
  const [busy, setBusy] = useState(false)
  const [avatarBusy, setAvatarBusy] = useState(false)
  const dirty = name.trim() !== user.name

  async function pickAvatar(e) {
    const file = e.target.files?.[0]
    // Reset so picking the same file again re-fires onChange.
    e.target.value = ''
    if (!file) return
    setError('')
    setSuccess('')
    setAvatarBusy(true)
    try {
      const avatar = await resizeAvatar(file)
      const { data } = await api.put('/settings/avatar', { avatar })
      setUser(data.data)
      setSuccess('Profile picture updated.')
    } catch (err) {
      setError(err.response?.data?.message || err.message || 'Something went wrong. Try again.')
    } finally {
      setAvatarBusy(false)
    }
  }

  async function removeAvatar() {
    if (!confirm('Remove your profile picture?')) return
    setError('')
    setSuccess('')
    setAvatarBusy(true)
    try {
      const { data } = await api.delete('/settings/avatar')
      setUser(data.data)
      setSuccess('Profile picture removed.')
    } catch (err) {
      setError(err.response?.data?.message || 'Something went wrong. Try again.')
    } finally {
      setAvatarBusy(false)
    }
  }

  async function submit(e) {
    e.preventDefault()
    setError('')
    setSuccess('')
    setBusy(true)
    try {
      const { data } = await api.patch('/settings/profile', { name: name.trim() })
      setUser(data.data)
      setSuccess('Saved.')
    } catch (err) {
      setError(err.response?.data?.message || 'Something went wrong. Try again.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card>
      <form onSubmit={submit}>
        {/* Identity strip: who you are at a glance, plan on the right.
            The avatar doubles as the change-picture trigger; type="button"
            everywhere here - these controls live inside the name-save form. */}
        <div className="flex items-center gap-3 border-b border-border px-5 py-4">
          <input
            ref={fileRef}
            type="file"
            accept="image/jpeg,image/png,image/webp,image/gif"
            className="hidden"
            onChange={pickAvatar}
          />
          <button
            type="button"
            onClick={() => fileRef.current?.click()}
            disabled={avatarBusy}
            aria-label="Change profile picture"
            title="Change profile picture"
            className="group relative h-10 w-10 shrink-0 overflow-hidden rounded-full"
          >
            {user.avatar ? (
              <img src={user.avatar} alt="" className="h-full w-full object-cover" />
            ) : (
              <div className="flex h-full w-full items-center justify-center bg-accent-soft text-sm font-semibold text-accent">
                {user.name?.[0]?.toUpperCase() || 'U'}
              </div>
            )}
            <span
              className={`absolute inset-0 flex items-center justify-center bg-black/45 transition-opacity ${
                avatarBusy ? 'opacity-100' : 'opacity-0 group-hover:opacity-100'
              }`}
            >
              {avatarBusy ? (
                <Spinner className="h-4 w-4 border-white/40 border-t-white" />
              ) : (
                <Camera className="h-4 w-4 text-white" />
              )}
            </span>
          </button>
          <div className="min-w-0 flex-1">
            <div className="truncate text-sm font-medium text-text">{user.name}</div>
            <div className="truncate text-xs text-muted">{user.email}</div>
            {user.avatar && (
              <button
                type="button"
                onClick={removeAvatar}
                disabled={avatarBusy}
                className="mt-0.5 text-xs text-muted underline-offset-2 hover:text-danger hover:underline"
              >
                Remove photo
              </button>
            )}
          </div>
          <span className="rounded-full bg-accent-soft px-2.5 py-1 text-xs font-medium capitalize text-accent">
            {account?.plan ?? 'free'} plan
          </span>
        </div>

        <div className="space-y-4 px-5 py-5">
          <Field label="Name">
            <Input value={name} onChange={(e) => setName(e.target.value)} required maxLength={255} />
          </Field>
          <Field label="Email">
            <div className="relative">
              <Input value={user.email} disabled className="pr-9" />
              <Lock className="pointer-events-none absolute right-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted" />
            </div>
          </Field>
        </div>

        <CardFooter error={error} success={success}>
          <Button type="submit" disabled={busy || !name.trim() || !dirty}>
            {busy ? 'Saving…' : 'Save changes'}
          </Button>
        </CardFooter>
      </form>
    </Card>
  )
}

// Two-factor authentication.
//
// The enrollment modal is a four-step wizard held in local state - the codebase
// has no stepper component and one screen of state does not justify inventing
// one.
function TwoFactorCard() {
  const { user, setUser } = useAuth()
  const [open, setOpen] = useState(false)
  const [codesOpen, setCodesOpen] = useState(null) // string[] | null
  const [disabling, setDisabling] = useState(false)
  const [error, setError] = useState('')

  const on = !!user.two_factor_enabled

  async function withPasswordPrompt(path, label) {
    // These actions strip or reveal the second factor, so the API wants a code
    // from the authenticator (or a recovery code) every time - plus the
    // password when the account has one. Google-only accounts have none.
    let password = null
    if (user.has_password) {
      password = window.prompt(`${label}\n\nConfirm your password:`)
      if (!password) return null
    }

    const code = window.prompt(
      `${label}\n\nEnter a code from your authenticator app (or a recovery code):`
    )
    if (!code) return null

    return user.has_password ? { current_password: password, code } : { code }
  }

  async function showCodes(regenerate = false) {
    setError('')
    const body = await withPasswordPrompt(
      regenerate ? 'Replace your recovery codes' : 'Show your recovery codes',
      regenerate ? 'Replace recovery codes' : 'Show recovery codes'
    )
    if (!body) return

    try {
      const path = regenerate
        ? '/settings/two-factor/recovery-codes/regenerate'
        : '/settings/two-factor/recovery-codes'
      const { data } = await api.post(path, body)
      setCodesOpen(data.recovery_codes)
    } catch (err) {
      setError(err.response?.data?.message || 'That did not work. Try again.')
    }
  }

  async function turnOff() {
    setError('')
    const body = await withPasswordPrompt(
      'Turn off two-factor authentication',
      'Turn off two-factor authentication'
    )
    if (!body) return

    setDisabling(true)
    try {
      const { data } = await api.delete('/settings/two-factor', { data: body })
      setUser(data.data)
    } catch (err) {
      setError(err.response?.data?.message || 'Could not turn it off.')
    } finally {
      setDisabling(false)
    }
  }

  return (
    <>
      <Card>
        <div className="flex flex-col gap-4 px-5 py-5 sm:flex-row sm:items-start sm:justify-between">
          <div className="flex min-w-0 gap-3">
            {on ? (
              <ShieldCheck className="mt-0.5 h-5 w-5 shrink-0 text-success" />
            ) : (
              <ShieldOff className="mt-0.5 h-5 w-5 shrink-0 text-muted" />
            )}
            <div className="min-w-0">
              <StatusPill status={on ? 'active' : 'disabled'} label={on ? 'On' : 'Off'} />
              {on && (
                <p className="mt-1 max-w-[56ch] text-sm text-muted">
                  Signing in needs a code from your authenticator app. Keep your recovery codes somewhere safe -
                  they are the only way back in if you lose the device.
                </p>
              )}
            </div>
          </div>

          <div className="flex shrink-0 flex-wrap gap-2">
            {on ? (
              <>
                <Button variant="outline" size="sm" onClick={() => showCodes(false)}>
                  Recovery codes
                </Button>
                <Button variant="ghost" size="sm" onClick={() => showCodes(true)}>
                  Replace codes
                </Button>
                <Button variant="danger" size="sm" onClick={turnOff} disabled={disabling}>
                  {disabling ? 'Turning off…' : 'Turn off'}
                </Button>
              </>
            ) : (
              <Button onClick={() => setOpen(true)}>Turn on</Button>
            )}
          </div>
        </div>

        {error && (
          <div className="border-t border-border px-5 py-3 text-sm text-danger">{error}</div>
        )}
      </Card>

      <EnrollTwoFactorModal
        open={open}
        onClose={() => setOpen(false)}
        onDone={(codes) => {
          setOpen(false)
          setCodesOpen(codes)
        }}
      />

      <RecoveryCodesModal codes={codesOpen} onClose={() => setCodesOpen(null)} />
    </>
  )
}

function EnrollTwoFactorModal({ open, onClose, onDone }) {
  const { user, setUser } = useAuth()
  const [step, setStep] = useState('password')
  const [password, setPassword] = useState('')
  const [setup, setSetup] = useState(null) // {secret, qr}
  const [code, setCode] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    if (!open) return
    // A password-less Google account has nothing to confirm, so it starts at
    // the QR.
    setStep(user.has_password ? 'password' : 'start')
    setPassword('')
    setCode('')
    setSetup(null)
    setError('')
  }, [open, user.has_password])

  useEffect(() => {
    if (step !== 'start') return
    begin()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [step])

  async function begin() {
    setBusy(true)
    setError('')
    try {
      const body = user.has_password ? { current_password: password } : {}
      const { data } = await api.post('/settings/two-factor', body)
      setSetup(data.data)
      setStep('scan')
    } catch (err) {
      setError(
        err.response?.data?.errors?.current_password?.[0] ||
          err.response?.data?.message ||
          'Could not start the setup.'
      )
      // A password-less account that is refused (stale sign-in) has nothing
      // to retry here - stop the spinner and leave just the message.
      setStep(user.has_password ? 'password' : 'failed')
    } finally {
      setBusy(false)
    }
  }

  async function confirm(e) {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      const { data } = await api.post('/settings/two-factor/confirm', { code: code.trim() })
      setUser(data.data)
      onDone(data.recovery_codes)
    } catch (err) {
      setError(err.response?.data?.errors?.code?.[0] || 'That code is not valid.')
      setCode('')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={open} onClose={busy ? undefined : onClose} title="Turn on two-factor">
      {error && (
        <div className="mb-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>
      )}

      {step === 'password' && (
        <form
          onSubmit={(e) => {
            e.preventDefault()
            setStep('start')
          }}
          className="space-y-4"
        >
          <Field label="Current password">
            <PasswordInput
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              autoComplete="current-password"
              required
              autoFocus
            />
          </Field>
          <div className="flex justify-end gap-2">
            <Button variant="outline" type="button" onClick={onClose}>
              Cancel
            </Button>
            <Button type="submit" disabled={!password}>
              Continue
            </Button>
          </div>
        </form>
      )}

      {step === 'failed' && (
        <div className="flex justify-end">
          <Button variant="outline" type="button" onClick={onClose}>
            Close
          </Button>
        </div>
      )}

      {(step === 'start' || (step === 'scan' && !setup)) && (
        <div className="flex justify-center py-8">
          <Spinner />
        </div>
      )}

      {step === 'scan' && setup && (
        <div className="space-y-4">
          <p className="text-sm text-muted">
            Scan this with your authenticator app, then enter the six-digit code it shows.
          </p>

          {/* Always white: scanners fail on an inverted QR, so this is the one
              place in the app that must not follow the theme. */}
          <div className="flex justify-center">
            <div className="rounded-xl bg-white p-3">
              <img src={setup.qr} alt="" width={232} height={232} />
            </div>
          </div>

          <Field label="Can't scan? Enter this key manually">
            <CopyableMono value={setup.secret} />
          </Field>

          <form onSubmit={confirm} className="space-y-4">
            <Field label="Authentication code">
              <Input
                value={code}
                onChange={(e) => setCode(e.target.value)}
                inputMode="numeric"
                pattern="[0-9]*"
                maxLength={6}
                autoComplete="one-time-code"
                placeholder="000000"
                autoFocus
                required
              />
            </Field>
            <div className="flex justify-end gap-2">
              <Button variant="outline" type="button" onClick={onClose} disabled={busy}>
                Cancel
              </Button>
              <Button type="submit" disabled={busy || code.trim().length < 6}>
                {busy ? 'Verifying…' : 'Turn on'}
              </Button>
            </div>
          </form>
        </div>
      )}
    </Modal>
  )
}

// Shown once on enrollment and on demand afterwards.
//
// onClose is deliberately withheld until the checkbox is ticked: a stray
// backdrop click here loses the codes for good.
function RecoveryCodesModal({ codes, onClose }) {
  const [saved, setSaved] = useState(false)

  useEffect(() => {
    setSaved(false)
  }, [codes])

  if (!codes) return null

  function download() {
    const blob = new Blob([codes.join('\n') + '\n'], { type: 'text/plain' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = 'sendscape-recovery-codes.txt'
    a.click()
    URL.revokeObjectURL(url)
  }

  return (
    <Modal open onClose={saved ? onClose : undefined} title="Your recovery codes">
      <p className="mb-4 text-sm text-muted">
        Each code works once. They are the only way into your account if you lose your
        authenticator - keep them somewhere you can reach without it.
      </p>

      <div className="grid grid-cols-1 gap-2 rounded-lg bg-surface-2 p-4 font-mono text-sm text-text sm:grid-cols-2">
        {codes.map((c) => (
          <div key={c}>{c}</div>
        ))}
      </div>

      <div className="mt-4 flex flex-wrap gap-2">
        <Button variant="outline" size="sm" onClick={() => navigator.clipboard?.writeText(codes.join('\n'))}>
          Copy all
        </Button>
        <Button variant="outline" size="sm" onClick={download}>
          Download
        </Button>
      </div>

      <label className="mt-5 flex cursor-pointer items-start gap-2.5 text-sm text-muted">
        <input
          type="checkbox"
          checked={saved}
          onChange={(e) => setSaved(e.target.checked)}
          className="mt-0.5 h-4 w-4 shrink-0 cursor-pointer rounded border-border bg-surface-2 accent-accent"
        />
        <span>I have saved these codes somewhere safe.</span>
      </label>

      <div className="mt-5 flex justify-end">
        <Button onClick={onClose} disabled={!saved}>
          Done
        </Button>
      </div>
    </Modal>
  )
}

// Active dashboard sessions.
//
// Honest about what these are: bearer tokens, not server sessions. There is no
// idle timeout, and the IP is where the session STARTED - "last active" is the
// current figure. The strong part is that revoking is immediate, because the
// token is read from the database on every request.
function SessionsCard() {
  const { logout } = useAuth()
  const navigate = useNavigate()
  const [sessions, setSessions] = useState(null)
  const [busy, setBusy] = useState('')
  const [error, setError] = useState('')
  const [disconnected, setDisconnected] = useState([])
  const gate = useSkeletonGate(!!sessions)

  function load() {
    api
      .get('/settings/sessions')
      .then((r) => setSessions(r.data.data))
      .catch(() => setSessions([]))
  }

  useEffect(load, [])

  async function revoke(session) {
    setBusy(String(session.id))
    setError('')
    try {
      const { data } = await api.delete(`/settings/sessions/${session.id}`)
      if (data.signed_out) {
        // We just ended our own session - leave cleanly rather than waiting
        // for the next request to 401.
        navigate('/', { replace: true })
        await logout()
        return
      }
      load()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not revoke that session.')
    } finally {
      setBusy('')
    }
  }

  async function revokeOthers() {
    setBusy('others')
    setError('')
    setDisconnected([])
    try {
      const { data } = await api.post('/settings/sessions/revoke-others')
      setDisconnected(data.data?.disconnected_ai_apps ?? [])
      load()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not sign out the other sessions.')
    } finally {
      setBusy('')
    }
  }

  if (!gate.ready) {
    return gate.showSkeleton ? (
      <SkeletonGroup>
        <SkeletonList rows={2} />
      </SkeletonGroup>
    ) : null
  }

  return (
    <Card>
      <div className="divide-y divide-border">
        {sessions.map((s) => (
          <div key={s.id} className="flex items-start justify-between gap-4 px-5 py-4">
            <div className="min-w-0">
              <div className="flex flex-wrap items-center gap-2 text-sm font-medium text-text">
                {/* Raw user agent in the title, for support. */}
                <span title={s.user_agent || ''}>{s.label}</span>
                {s.current && (
                  <span className="rounded-full bg-accent-soft px-2 py-0.5 text-xs font-medium text-accent">
                    This device
                  </span>
                )}
              </div>
              <p className="mt-1 text-xs text-muted">
                {s.ip_address || 'Unknown IP'}
                {s.last_used_at ? ` · Last active ${formatDateTimeShort(s.last_used_at)}` : ''}
              </p>
            </div>
            <Button
              variant="ghost"
              size="sm"
              className="shrink-0"
              disabled={busy === String(s.id)}
              onClick={() => revoke(s)}
            >
              <Trash2 className="h-4 w-4 text-danger" />
              <span className="sr-only">{s.current ? 'Sign out' : 'Revoke'}</span>
            </Button>
          </div>
        ))}
      </div>

      {disconnected.length > 0 && (
        <div className="border-t border-border px-5 py-4">
          <AiDisconnectedNotice apps={disconnected} />
        </div>
      )}

      <CardFooter error={error} success="">
        <Button
          variant="outline"
          onClick={revokeOthers}
          disabled={busy === 'others' || sessions.length < 2}
        >
          {busy === 'others' ? 'Signing out…' : 'Sign out everywhere else'}
        </Button>
      </CardFooter>
    </Card>
  )
}

// "MY" -> "Malaysia", from the browser's own country names.
function countryName(code) {
  if (!code) return null
  try {
    return new Intl.DisplayNames(['en'], { type: 'region' }).of(code) ?? code
  } catch {
    return code
  }
}

// Display preferences. Deliberately narrow: a timezone and a clock format.
//
// Date ORDER stays DD/MM/YYYY for everyone (a partner rule), and the theme is
// a device property rather than an account one - it lives in localStorage and
// is surfaced here only so the control is findable, not so it syncs.
function PreferencesCard() {
  const { user, setUser } = useAuth()
  const [zones, setZones] = useState(null)
  const [timezone, setTimezone] = useState(user.timezone ?? Intl.DateTimeFormat().resolvedOptions().timeZone)
  const [timeFormat, setTimeFormat] = useState(user.time_format ?? '12')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')

  // Served by the API, not read from Intl: browser and PHP tzdata drift apart
  // by a few identifiers, and the mismatch would be a 422 on a value this very
  // form offered.
  useEffect(() => {
    api
      .get('/settings/timezones')
      .then((r) => setZones(r.data.data))
      .catch(() => setZones([]))
  }, [])

  const dirty = timezone !== user.timezone || timeFormat !== user.time_format

  async function save(e) {
    e.preventDefault()
    setBusy(true)
    setError('')
    setSuccess('')
    try {
      const { data } = await api.patch('/settings/preferences', {
        timezone,
        time_format: timeFormat,
      })
      // setUser also re-points the date formatter, so every timestamp on the
      // next render is already in the new zone.
      setUser(data.data)
      setSuccess('Saved.')
    } catch (err) {
      setError(err.response?.data?.message || 'Could not save your preferences.')
    } finally {
      setBusy(false)
    }
  }

  // Grouped by region so a 400-entry list is navigable.
  const grouped = (zones ?? []).reduce((acc, z) => {
    ;(acc[z.group] ??= []).push(z)
    return acc
  }, {})

  return (
    <Card>
      <form onSubmit={save}>
        <div className="space-y-4 px-5 py-5">
          <Field
            label="Timezone"
            hint="Dates and times across the dashboard and in your emails render in this zone. Display only - it does not move your quota reset."
          >
            {zones === null ? (
              <div className="flex h-10 items-center">
                <Spinner />
              </div>
            ) : (
              <Select value={timezone} onChange={(e) => setTimezone(e.target.value)}>
                {Object.keys(grouped)
                  .sort()
                  .map((group) => (
                    <optgroup key={group} label={group}>
                      {grouped[group].map((z) => (
                        <option key={z.id} value={z.id}>
                          {z.label} ({z.offset})
                        </option>
                      ))}
                    </optgroup>
                  ))}
              </Select>
            )}
          </Field>

          <Field
            label="Country & quota timezone"
            hint="Your daily sending limit resets at midnight here. Locked - contact support to change it."
          >
            <div className="flex h-10 items-center gap-2 rounded-lg border border-border bg-surface-2 px-3 text-sm text-text">
              <Lock className="h-3.5 w-3.5 shrink-0 text-muted" />
              {user.quota_timezone
                ? [countryName(user.country), user.quota_timezone].filter(Boolean).join(' · ')
                : 'Not set yet'}
            </div>
          </Field>

          <Field label="Clock">
            <Select value={timeFormat} onChange={(e) => setTimeFormat(e.target.value)}>
              <option value="12">12-hour (9:00 AM)</option>
              <option value="24">24-hour (09:00)</option>
            </Select>
          </Field>

          <div className="flex items-center justify-between gap-4 border-t border-border pt-4">
            <div className="min-w-0">
              <div className="text-sm font-medium text-text">Appearance</div>
              <p className="mt-1 text-xs text-muted">Saved on this device.</p>
            </div>
            <ThemeToggle />
          </div>
        </div>

        <CardFooter error={error} success={success}>
          <Button type="submit" disabled={busy || !dirty}>
            {busy ? 'Saving…' : 'Save changes'}
          </Button>
        </CardFooter>
      </form>
    </Card>
  )
}

function PasswordCard() {
  const { user, setUser } = useAuth()
  const hasPassword = user.has_password
  const [current, setCurrent] = useState('')
  const [password, setPassword] = useState('')
  const [confirmation, setConfirmation] = useState('')
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')
  const [disconnected, setDisconnected] = useState([])
  const [busy, setBusy] = useState(false)

  async function submit(e) {
    e.preventDefault()
    setError('')
    setSuccess('')
    setDisconnected([])
    setBusy(true)
    try {
      const payload = { password, password_confirmation: confirmation }
      if (hasPassword) payload.current_password = current
      const { data } = await api.put('/settings/password', payload)
      setUser(data.data)
      setDisconnected(data.disconnected_ai_apps ?? [])
      setCurrent('')
      setPassword('')
      setConfirmation('')
      setSuccess(
        hasPassword
          ? 'Password changed. Other sessions were signed out.'
          : 'Password set. You can now log in with email too.'
      )
    } catch (err) {
      setError(err.response?.data?.message || 'Something went wrong. Try again.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card>
      <form onSubmit={submit}>
        <div className="space-y-4 px-5 py-5">
          {hasPassword && (
            <Field label="Current password">
              <PasswordInput
                value={current}
                onChange={(e) => setCurrent(e.target.value)}
                required
                placeholder="••••••••"
                autoComplete="current-password"
              />
            </Field>
          )}
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="New password" hint="At least 8 characters.">
              <PasswordInput
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                required
                minLength={8}
                placeholder="••••••••"
                autoComplete="new-password"
              />
            </Field>
            <Field label="Confirm new password">
              <PasswordInput
                value={confirmation}
                onChange={(e) => setConfirmation(e.target.value)}
                required
                placeholder="••••••••"
                autoComplete="new-password"
              />
            </Field>
          </div>
          <p className="text-xs text-muted">
            Saving a new password signs out your other sessions and disconnects your AI assistants (MCP). You will
            need to connect them again. API keys and SMTP credentials keep working.
          </p>
          <AiDisconnectedNotice apps={disconnected} />
        </div>

        <CardFooter error={error} success={success}>
          <Button type="submit" disabled={busy}>
            {busy ? 'Saving…' : hasPassword ? 'Change password' : 'Set password'}
          </Button>
        </CardFooter>
      </form>
    </Card>
  )
}
