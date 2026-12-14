import { useEffect, useState } from 'react'
import { Gauge } from 'lucide-react'
import api from '../lib/api'
import { formatDate } from '../lib/dates'
import { Button, Card, Field, Input } from './ui'
import QuotaBar from './QuotaBar'

// Sending controls on the Health page (2026-12-05): the account's own
// monthly sending limit (Mailgun's custom limit). GET /sending-controls;
// writes need keys.write.
export default function SendingControls({ canWrite }) {
  const [state, setState] = useState(null)

  function load() {
    api
      .get('/sending-controls')
      .then((r) => setState(r.data.data))
      .catch(() => setState(false))
  }
  useEffect(load, [])

  if (!state) return null

  return (
    <div className="mb-6 grid gap-4 lg:grid-cols-2">
      <CustomLimitCard limit={state.custom_limit} canWrite={canWrite} onChanged={setState} />
    </div>
  )
}

function CustomLimitCard({ limit, canWrite, onChanged }) {
  const [value, setValue] = useState(limit.limit ?? '')
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')

  useEffect(() => setValue(limit.limit ?? ''), [limit.limit])

  async function save(next) {
    setBusy(true)
    setMessage('')
    try {
      const r = await api.put('/sending-controls/custom-limit', { limit: next === '' ? null : Number(next) })
      onChanged(r.data.data)
    } catch (err) {
      setMessage(err.response?.data?.errors?.limit?.[0] || err.response?.data?.message || 'Could not save. Try again.')
    } finally {
      setBusy(false)
    }
  }

  async function reenable() {
    setBusy(true)
    setMessage('')
    try {
      const r = await api.post('/sending-controls/custom-limit/enable')
      onChanged(r.data.data)
    } catch (err) {
      setMessage(err.response?.data?.message || 'Could not re-enable. Try again.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card className="p-5">
      <div className="mb-2 flex items-center gap-2">
        <Gauge className="size-4 text-muted" aria-hidden="true" />
        <h3 className="text-sm font-medium text-text">Custom sending limit</h3>
      </div>
      <p className="text-sm text-muted">
        Your own monthly cap, below your plan limit - a guard against a leaked API key or a loop in your code. When it
        is reached, sending stops until you re-enable it or the period resets.
      </p>

      {limit.limit !== null && (
        <div className="mt-3">
          <QuotaBar label="This period" used={limit.used} limit={limit.limit} />
          {limit.disabled && (
            <p className="mt-2 text-xs text-danger">Sending is stopped: the limit was reached. It resets on {formatDate(limit.resets_on)}.</p>
          )}
          {limit.reenabled_for_period && (
            <p className="mt-2 text-xs text-muted">Re-enabled for this period. The limit applies again from {formatDate(limit.resets_on)}.</p>
          )}
        </div>
      )}

      {canWrite && (
        <div className="mt-4 flex flex-wrap items-end gap-2">
          <Field label="Emails per month">
            <Input
              type="number"
              min={1}
              value={value}
              onChange={(e) => setValue(e.target.value)}
              placeholder="No limit"
              className="w-40"
            />
          </Field>
          <Button size="sm" onClick={() => save(value)} disabled={busy}>
            Save
          </Button>
          {limit.limit !== null && (
            <Button size="sm" variant="outline" onClick={() => save('')} disabled={busy}>
              Remove limit
            </Button>
          )}
          {limit.disabled && (
            <Button size="sm" variant="outline" onClick={reenable} disabled={busy}>
              Re-enable sending
            </Button>
          )}
        </div>
      )}
      {message && <p className="mt-2 text-xs text-danger">{message}</p>}
    </Card>
  )
}
