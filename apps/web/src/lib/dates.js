// Every user-visible date in the app goes through this module. Formats are
// pinned to en-GB so ordering is always DD/MM/YYYY (day-first) no
// matter what locale the browser reports — a bare toLocaleString() renders
// 8/15/2026 for a US visitor, which is ambiguous next to our own 15/08/2026.
//
// The account's timezone and clock preference live here as MODULE state rather
// than as arguments, so every existing call site keeps calling formatDate(x)
// with one argument and silently starts rendering in the user's zone.
// AuthContext is the ONLY writer — see the setUser wrapper there.

let tz // undefined = browser-local (public pages, logged out)
let hour12 = true // matches the pre-preferences rendering exactly

export function setDateConfig(user) {
  tz = user?.timezone || undefined
  hour12 = user?.time_format !== '24'
}

const DMY = { day: '2-digit', month: '2-digit', year: 'numeric' }
const DATE_ONLY = /^\d{4}-\d{2}-\d{2}$/

// Date-only strings (Y-m-d, e.g. quota resets_on, voucher expiry) are CALENDAR
// DATES, not instants — they carry no timezone at all. new Date('2026-09-01')
// would parse as UTC midnight and render a day early for any browser behind
// MYT, so they are pinned to local midnight; and re-rendering them in someone
// else's zone would shift them a day for the same reason, so they deliberately
// opt OUT of the timeZone option below. Everything else is an ISO-8601 instant
// from the API and IS rendered in the account's zone.
function parse(value) {
  if (value instanceof Date) return { date: value, zoned: true }
  const dateOnly = DATE_ONLY.test(value)
  return { date: new Date(dateOnly ? `${value}T00:00:00` : value), zoned: !dateOnly }
}

function opts(zoned, extra) {
  return zoned && tz ? { ...extra, timeZone: tz } : extra
}

// en-GB gives us day-first ordering but also forces a 24-hour clock, so the
// time helpers have to ask for hour12 explicitly. That in turn renders the
// marker lowercase ("9:00 am"), hence the uppercase pass. Switching to en-US
// to get "AM" for free is not an option — Intl applies the locale's own field
// order, so en-US drags the date back to 08/15/2026 even with explicit
// day/month/year options.
function ampm(formatted) {
  return formatted.replace(/\b(am|pm)\b/i, (m) => m.toUpperCase())
}

// 15/08/2026
export function formatDate(value) {
  if (!value) return ''
  const { date, zoned } = parse(value)
  return date.toLocaleDateString('en-GB', opts(zoned, DMY))
}

// 15/08/2026, 9:00:46 AM — full timestamps (send logs, audit-style detail views)
export function formatDateTime(value) {
  if (!value) return ''
  const { date, zoned } = parse(value)
  const out = date.toLocaleString(
    'en-GB',
    opts(zoned, { ...DMY, hour: 'numeric', minute: '2-digit', second: '2-digit', hour12 })
  )
  return hour12 ? ampm(out) : out
}

// 15/08/2026, 9:00 AM — compact lists where seconds are noise
export function formatDateTimeShort(value) {
  if (!value) return ''
  const { date, zoned } = parse(value)
  const out = date.toLocaleString(
    'en-GB',
    opts(zoned, { ...DMY, hour: 'numeric', minute: '2-digit', hour12 })
  )
  return hour12 ? ampm(out) : out
}

// 9:00:46 AM — time of day only, for live "last checked" style captions
export function formatTime(value) {
  if (!value) return ''
  const { date, zoned } = parse(value)
  const out = date.toLocaleTimeString(
    'en-GB',
    opts(zoned, { hour: 'numeric', minute: '2-digit', second: '2-digit', hour12 })
  )
  return hour12 ? ampm(out) : out
}

// 2026-08-15T09:00 — the value shape <input type="datetime-local"> speaks,
// rendered in the given zone (default: the account's). The input itself is
// naive, so whoever submits the value must send the zone alongside it - the
// broadcast scheduler does (scheduled_at + timezone).
export function toDateTimeLocal(value, zone = tz) {
  const date = value instanceof Date ? value : new Date(value)
  const parts = new Intl.DateTimeFormat('en-GB', {
    ...(zone ? { timeZone: zone } : {}),
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  }).formatToParts(date)
  const get = (type) => parts.find((p) => p.type === type)?.value
  return `${get('year')}-${get('month')}-${get('day')}T${get('hour')}:${get('minute')}`
}

// 15/08 — chart axis ticks, where a full year does not fit
export function formatDayShort(value) {
  if (!value) return ''
  const { date, zoned } = parse(value)
  return date.toLocaleDateString('en-GB', opts(zoned, { day: '2-digit', month: '2-digit' }))
}
