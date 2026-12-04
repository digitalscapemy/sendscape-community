import { dayKey } from '../components/DateRangePicker'

// Stats ranges + chart series shared by the customer Overview and the
// superadmin Email metrics page (components in components/OverviewKit.jsx).

// `params` is what the stats endpoint gets; `start` is the local first day,
// used to label the menu before the server has answered. This month is the
// default.
const firstOfMonth = () => {
  const d = new Date()
  return new Date(d.getFullYear(), d.getMonth(), 1)
}
const daysBack = (n) => {
  const d = new Date()
  return new Date(d.getFullYear(), d.getMonth(), d.getDate() - (n - 1))
}
export const RANGES = [
  { key: 'month', label: 'This month', params: () => ({ from: dayKey(firstOfMonth()), to: dayKey(new Date()) }), start: firstOfMonth },
  ...[7, 14, 30].map((n) => ({ key: n, label: `Last ${n} days`, params: () => ({ range: n }), start: () => daysBack(n) })),
  { key: 'all', label: 'All time', params: () => ({ range: 'all' }), start: null },
]
export const rangeOf = (key) => RANGES.find((r) => r.key === key)

export const SERIES_META = [
  { key: 'accepted', label: 'Accepted', colorVar: '--chart-accepted' },
  { key: 'delivered', label: 'Delivered', colorVar: '--chart-delivered' },
  { key: 'bounced', label: 'Bounced', colorVar: '--chart-bounced' },
  { key: 'complained', label: 'Complained', colorVar: '--chart-complained' },
  { key: 'failed', label: 'Failed', colorVar: '--chart-failed' },
]

// LineChart series from a stats payload. delayed = still in transit; charted
// with accepted so the lines keep meaning "in flight / arrived / refused /
// reported".
export function chartSeries(stats) {
  return SERIES_META.map((s) => ({
    ...s,
    values: s.key === 'accepted'
      ? stats.series.accepted.map((v, i) => v + (stats.series.delayed?.[i] ?? 0))
      : stats.series[s.key],
  }))
}

// Delta vs the previous period; null (no badge) when there is no baseline.
export function deltaOf(cur, prev) {
  if (!prev) return null
  return (cur - prev) / prev
}
