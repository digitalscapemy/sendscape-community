import { useEffect, useState } from 'react'
import api from '../lib/api'
import { Select, Spinner } from './ui'

// The zone list is served by the API, not read from Intl: browser and PHP
// tzdata drift apart by a few identifiers, and the mismatch would be a 422 on
// a value this very picker offered. Grouped by region so ~400 entries are
// navigable. onZones hands the loaded list to the parent (e.g. to check that
// a browser-detected default is actually in it).
export default function TimezoneSelect({ value, onChange, onZones, disabled }) {
  const [zones, setZones] = useState(null)

  useEffect(() => {
    api
      .get('/settings/timezones')
      .then((r) => {
        setZones(r.data.data)
        onZones?.(r.data.data)
      })
      .catch(() => setZones([]))
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  if (zones === null) {
    return (
      <div className="flex h-10 items-center">
        <Spinner />
      </div>
    )
  }

  const grouped = zones.reduce((acc, z) => {
    ;(acc[z.group] ??= []).push(z)
    return acc
  }, {})

  return (
    <Select value={value} onChange={(e) => onChange(e.target.value)} disabled={disabled}>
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
  )
}
