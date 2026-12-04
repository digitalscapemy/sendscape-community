import { ALL_TIME } from '../components/DateRangePicker'

// Domain + date filters as URL query params, shared by Email Metrics and Email
// Logs so a metrics tile can open the log already filtered (and a filtered log
// survives a reload or a shared link).

export function filtersFromParams(params) {
  const domain = params.get('domain_id')
  const from = params.get('from')
  const to = params.get('to')
  return {
    status: params.get('status') || 'all',
    domainId: domain ? Number(domain) : null,
    range: from || to ? { preset: params.get('range') || 'custom', from, to } : ALL_TIME,
  }
}

export function filtersToParams({ status = 'all', domainId = null, range = ALL_TIME }) {
  const params = new URLSearchParams()
  if (status !== 'all') params.set('status', status)
  if (domainId) params.set('domain_id', domainId)
  if (range.from) params.set('from', range.from)
  if (range.to) params.set('to', range.to)
  if (range.from && range.preset !== 'custom') params.set('range', range.preset)
  return params
}
