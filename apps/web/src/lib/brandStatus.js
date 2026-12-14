import { dash } from './paths'

// Link to the brand verification page, preselecting the domain's brand.
export function brandPageLink(domain) {
  const b = domain?.brand
  const q = new URLSearchParams()
  if (b?.brand_id) q.set('brand', String(b.brand_id))
  if (domain?.domain) q.set('domain', domain.domain)
  return dash(null, `/brand-verification${q.toString() ? `?${q}` : ''}`)
}
