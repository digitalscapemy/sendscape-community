// Fetches the live plan catalog for a build and publishes it on globalThis,
// where src/lib/planCatalog.js picks it up. Call it BEFORE importing any module
// that renders plan copy - they resolve the catalog once, at evaluation time.
//
// Same rule as the SEO config fetch in prerender.mjs: any failure falls back to
// the code defaults. A backend outage must never fail a deploy.

// Deliberately NOT importing src/lib/planCatalog.js here: Node caches a module
// on first evaluation, so importing it before the global is set would pin
// every later importer to the defaults.
import { SITE_URL } from '../src/lib/snippets.js'

const hasFree = (list) => Array.isArray(list) && list.some((p) => p.name === 'free')

const PLANS_URL = process.env.PLANS_URL || `${SITE_URL}/api/plans`

export async function loadPlanCatalog(tag) {
  try {
    const res = await fetch(PLANS_URL, { signal: AbortSignal.timeout(10000), headers: { Accept: 'application/json' } })
    if (!res.ok) throw new Error(`HTTP ${res.status}`)
    const body = await res.json()
    const catalog = { data: body.data, marketing: body.marketing ?? [] }
    if (!hasFree(catalog.data) || !hasFree(catalog.marketing)) throw new Error('catalog has no free plan')
    globalThis.__SENDSCAPE_PLANS__ = catalog
    console.log(`${tag}: plan catalog from ${PLANS_URL} (${catalog.data.length} + ${catalog.marketing.length} plans)`)
    return catalog
  } catch (e) {
    console.warn(`${tag}: plan catalog unavailable (${e.message}) - using code defaults`)
    return null
  }
}
