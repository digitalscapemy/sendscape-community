import { useEffect, useMemo, useState } from 'react'
import { Clock, Globe, Loader2, Lock, X } from 'lucide-react'
import { useAuth } from '../auth/AuthContext'
import api from '../lib/api'
import { Button, Field, Modal, Select, Spinner } from './ui'

// Required popup for accounts with no quota timezone yet: everything created
// before it was captured at signup, plus Google sign-ins (no register form).
//
// Country first, the timezone follows: a one-zone country (Malaysia aside
// from Kuching, Singapore, UK...) needs nothing else; a multi-zone one
// (US, Indonesia, Australia) narrows the list to its own zones. The daily
// sending limit resets at midnight in that zone, and both are LOCKED once
// saved - a zone you could keep changing would be a fresh day of quota on
// demand - so the popup cannot be dismissed and says so plainly.
//
// Rendered by Protected ON TOP of the dashboard (unlike VerifyEmailGate, nothing
// here depends on the answer to render the page behind it).

const browserZone = () => Intl.DateTimeFormat().resolvedOptions().timeZone || ''

// Country names come from the browser, so the API ships codes only.
function countryNamer() {
  try {
    const names = new Intl.DisplayNames(['en'], { type: 'region' })
    return (code) => names.of(code) ?? code
  } catch {
    return (code) => code
  }
}

export default function QuotaTimezoneGate() {
  const { setUser } = useAuth()
  const [countries, setCountries] = useState(null)
  const [country, setCountry] = useState('')
  const [zone, setZone] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)

  const nameOf = useMemo(countryNamer, [])
  const sorted = useMemo(
    () => (countries ?? []).map((c) => ({ ...c, name: nameOf(c.code) })).sort((a, b) => a.name.localeCompare(b.name)),
    [countries, nameOf],
  )
  const current = sorted.find((c) => c.code === country)

  // The country's zone follows automatically: the browser's own when it is
  // in that country, else the country's main zone.
  function pickCountry(code, list = sorted) {
    const entry = list.find((c) => c.code === code)
    setCountry(code)
    if (!entry) return setZone('')
    const own = browserZone()
    setZone(entry.zones.some((z) => z.id === own) ? own : entry.default)
  }

  useEffect(() => {
    api
      .get('/settings/countries', { params: { zone: browserZone() } })
      .then(({ data }) => {
        setCountries(data.data)
        const start = data.suggested ?? 'MY'
        const entry = data.data.find((c) => c.code === start)
        setCountry(entry ? start : '')
        if (entry) {
          const own = browserZone()
          setZone(entry.zones.some((z) => z.id === own) ? own : entry.default)
        }
      })
      .catch(() => setError('Could not load the country list. Refresh to try again.'))
  }, [])

  async function submit(e) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try {
      const { data } = await api.post('/settings/quota-timezone', { country, timezone: zone })
      setUser(data.data)
    } catch (err) {
      const errors = err.response?.data?.errors
      setError(errors?.country?.[0] ?? errors?.timezone?.[0] ?? err.response?.data?.message ?? 'Could not save.')
      setBusy(false)
    }
  }

  const zoneRow = current?.zones.find((z) => z.id === zone)
  // Only ask when the choice changes the reset: Malaysia's two zones (Kuala
  // Lumpur, Kuching) are both +08:00, so it gets no picker at all.
  const needsPick = !!current && new Set(current.zones.map((z) => z.offset)).size > 1

  return (
    <Modal open onClose={() => {}}>
      <span className="mb-4 flex h-11 w-11 items-center justify-center rounded-xl bg-accent-soft text-accent">
        <Globe className="h-5 w-5" />
      </span>
      <h2 className="text-lg font-semibold text-text">Confirm your country</h2>
      <p className="mt-1.5 text-sm text-muted">
        Your daily sending limit resets at midnight in your country's timezone. We picked the one
        your browser reports - check it before you save.
      </p>

      <form onSubmit={submit} className="mt-5 space-y-4">
        <Field label="Country">
          {countries === null ? (
            <div className="flex h-10 items-center">
              <Spinner />
            </div>
          ) : (
            <Select value={country} onChange={(e) => pickCountry(e.target.value)} disabled={busy} required>
              <option value="" disabled>
                Choose a country
              </option>
              {sorted.map((c) => (
                <option key={c.code} value={c.code}>
                  {c.name}
                </option>
              ))}
            </Select>
          )}
        </Field>

        {current &&
          (needsPick ? (
            <Field label="Timezone" hint={`${current.name} spans several timezones - pick yours.`}>
              <Select value={zone} onChange={(e) => setZone(e.target.value)} disabled={busy}>
                {current.zones.map((z) => (
                  <option key={z.id} value={z.id}>
                    {z.label} ({z.offset})
                  </option>
                ))}
              </Select>
            </Field>
          ) : (
            zoneRow && (
              <div className="flex items-center gap-2 rounded-lg border border-border px-3 py-2.5 text-sm">
                <Clock className="h-4 w-4 shrink-0 text-accent" />
                <span className="text-muted">Timezone</span>
                <span className="ml-auto font-medium text-text">
                  {zoneRow.label} ({zoneRow.offset})
                </span>
              </div>
            )
          ))}

        <p className="flex items-start gap-2 rounded-lg bg-surface-2 px-3 py-2.5 text-xs text-muted">
          <Lock className="mt-0.5 h-3.5 w-3.5 shrink-0" />
          Your country and timezone are locked once saved. To change them later, contact support.
          Your monthly limit still resets on your billing date.
        </p>

        {error && (
          <p className="flex items-start gap-1.5 text-sm text-danger">
            <X className="mt-0.5 h-3.5 w-3.5 shrink-0" />
            {error}
          </p>
        )}

        <Button type="submit" className="w-full" disabled={busy || !country || !zone}>
          {busy && <Loader2 className="h-4 w-4 animate-spin" />}
          {busy ? 'Saving…' : 'Confirm'}
        </Button>
      </form>
    </Modal>
  )
}
