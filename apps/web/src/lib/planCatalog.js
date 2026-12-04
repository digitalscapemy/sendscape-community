// The plan catalog (GET /api/plans) that every static mention of a plan -
// marketing copy, meta descriptions, JSON-LD offers, the docs tables, the
// skill bundle and llms.txt - is rendered from, so a re-price in superadmin >
// Plans followed by SEO > Publish updates all of them at once.
//
// Resolved ONCE, when this module is first evaluated, because the copy that
// reads it lives in module-level constants (content.js, seoPages.js, ...):
//   - build scripts: scripts/plan-catalog.mjs fetches the live catalog and sets
//     globalThis.__SENDSCAPE_PLANS__ BEFORE importing anything that reads it
//   - browser: the prerender embeds the same JSON in every page as
//     <script type="application/json" id="sendscape-plans">; module scripts are
//     deferred, so the element is parsed before this runs
//   - otherwise (vite dev, a build with the backend down): DEFAULT_PLANS
//
// Plain JS with no imports: the build scripts load it from Node.

// The catalog as of 2026-11-06 (Resend parity baseline). Only a fallback - keep it roughly current.
// price_cents / overage_per_1000_cents are the legacy MYR prices; public copy
// uses the USD columns through planPrice() / planOverage().
export const DEFAULT_PLANS = {
  data: [
    { name: 'free', family: 'free', label: 'Free', price_cents: 0, price_usd_cents: 0, monthly_limit: 5000, daily_limit: 100, domain_limit: 3, seat_limit: 1, webhook_limit: 1, log_retention_days: 30, is_featured: false },
    { name: 'starter', family: 'starter', label: 'Pro', price_cents: 6900, price_usd_cents: 2000, monthly_limit: 50000, daily_limit: 50000, domain_limit: 10, seat_limit: 3, webhook_limit: 5, log_retention_days: 90, overage_per_1000_cents: 400, overage_usd_per_1000_cents: 90, is_featured: true },
    { name: 'starter-100k', family: 'starter', label: 'Pro · 100k', price_cents: 0, price_usd_cents: 3500, monthly_limit: 100000, daily_limit: 100000, domain_limit: 10, seat_limit: 3, webhook_limit: 5, log_retention_days: 90, overage_usd_per_1000_cents: 90, is_featured: false },
    { name: 'growth', family: 'growth', label: 'Scale', price_cents: 29900, price_usd_cents: 9000, monthly_limit: 100000, daily_limit: 100000, domain_limit: 1000, seat_limit: 10, webhook_limit: 10, log_retention_days: 90, overage_per_1000_cents: 400, overage_usd_per_1000_cents: 90, is_featured: false },
    { name: 'growth-200k', family: 'growth', label: 'Scale · 200k', price_cents: 0, price_usd_cents: 16000, monthly_limit: 200000, daily_limit: 200000, domain_limit: 1000, seat_limit: 10, webhook_limit: 10, log_retention_days: 90, overage_usd_per_1000_cents: 80, is_featured: false },
    { name: 'growth-500k', family: 'growth', label: 'Scale · 500k', price_cents: 0, price_usd_cents: 35000, monthly_limit: 500000, daily_limit: 500000, domain_limit: 1000, seat_limit: 10, webhook_limit: 10, log_retention_days: 90, overage_usd_per_1000_cents: 70, is_featured: false },
    { name: 'growth-1m', family: 'growth', label: 'Scale · 1M', price_cents: 0, price_usd_cents: 65000, monthly_limit: 1000000, daily_limit: 1000000, domain_limit: 1000, seat_limit: 10, webhook_limit: 10, log_retention_days: 90, overage_usd_per_1000_cents: 65, is_featured: false },
    { name: 'growth-1500k', family: 'growth', label: 'Scale · 1.5M', price_cents: 0, price_usd_cents: 82500, monthly_limit: 1500000, daily_limit: 1500000, domain_limit: 1000, seat_limit: 10, webhook_limit: 10, log_retention_days: 90, overage_usd_per_1000_cents: 52, is_featured: false },
    { name: 'growth-2500k', family: 'growth', label: 'Scale · 2.5M', price_cents: 0, price_usd_cents: 115000, monthly_limit: 2500000, daily_limit: 2500000, domain_limit: 1000, seat_limit: 10, webhook_limit: 10, log_retention_days: 90, overage_usd_per_1000_cents: 46, is_featured: false },
  ],
  marketing: [
    { name: 'free', family: 'free', label: 'Marketing Free', price_cents: 0, price_usd_cents: 0, contact_limit: 1000, is_featured: false },
    { name: 'starter', family: 'starter', label: 'Pro Marketing', price_cents: 12900, price_usd_cents: 4000, contact_limit: 5000, is_featured: true },
    { name: 'starter-10k', family: 'starter', label: 'Pro Marketing · 10k', price_cents: 0, price_usd_cents: 8000, contact_limit: 10000, is_featured: false },
    { name: 'starter-15k', family: 'starter', label: 'Pro Marketing · 15k', price_cents: 0, price_usd_cents: 12000, contact_limit: 15000, is_featured: false },
    { name: 'growth', family: 'starter', label: 'Pro Marketing · 25k', price_cents: 44900, price_usd_cents: 18000, contact_limit: 25000, is_featured: false },
    { name: 'growth-50k', family: 'starter', label: 'Pro Marketing · 50k', price_cents: 0, price_usd_cents: 25000, contact_limit: 50000, is_featured: false },
    { name: 'growth-100k', family: 'starter', label: 'Pro Marketing · 100k', price_cents: 0, price_usd_cents: 45000, contact_limit: 100000, is_featured: false },
    { name: 'starter-150k', family: 'starter', label: 'Pro Marketing · 150k', price_cents: 0, price_usd_cents: 65000, contact_limit: 150000, is_featured: false },
  ],
}

export const PLAN_CATALOG_ELEMENT_ID = 'sendscape-plans'

// Broadcast emails a month on the free marketing tier. A backend constant, not
// part of the catalog.
export const FREE_BROADCAST_CAP = 4000

// A catalog is only usable if both products have a free plan - every piece of
// copy is written around one.
export function validCatalog(c) {
  return !!(
    c &&
    Array.isArray(c.data) &&
    Array.isArray(c.marketing) &&
    c.data.some((p) => p.name === 'free') &&
    c.marketing.some((p) => p.name === 'free')
  )
}

function embedded() {
  if (globalThis.__SENDSCAPE_PLANS__) return globalThis.__SENDSCAPE_PLANS__
  if (typeof document === 'undefined') return null
  try {
    return JSON.parse(document.getElementById(PLAN_CATALOG_ELEMENT_ID)?.textContent || 'null')
  } catch {
    return null
  }
}

const found = embedded()
export const PLAN_CATALOG = validCatalog(found) ? { data: found.data, marketing: found.marketing } : DEFAULT_PLANS

/** 5000 -> "5,000". Fixed locale so Node and every browser agree. */
export const num = (n) => Number(n).toLocaleString('en-US')

/** 1500 -> "$15", 1550 -> "$15.50", 0 -> "Free". */
export const priceLabel = (cents) => (cents ? `$${(cents / 100).toFixed(cents % 100 ? 2 : 0)}` : 'Free')

// Prices are in USD. A catalog row from a backend that predates the USD
// columns falls back to DEFAULT_PLANS by name, so a public page can never
// show the legacy MYR price_cents as if it were dollars.
const fallbackRow = (p) =>
  [...DEFAULT_PLANS.data, ...DEFAULT_PLANS.marketing].find(
    (d) => d.name === p.name && d.label.startsWith('Marketing') === p.label.startsWith('Marketing')
  )

/** A plan's monthly price in USD cents (0 for free plans). */
export const planPrice = (p) => p.price_usd_cents ?? fallbackRow(p)?.price_usd_cents ?? 0

/** A paid plan's extra-emails price per 1,000 in USD cents, or null. */
export const planOverage = (p) =>
  planPrice(p) > 0 ? (p.overage_usd_per_1000_cents ?? fallbackRow(p)?.overage_usd_per_1000_cents ?? null) : null

// ------------------------------------------------------------ volume tiers
// A tier is an ordinary plan row; `family` names the key of its BASE row
// (rows from an older backend have no family and are their own). The pricing
// slider groups rows by family and picks the smallest tier that covers the
// chosen volume. Prose and teasers use the base rows only.

/** Emails a month (transactional) or contacts (marketing). */
export const planVolume = (p) => p.monthly_limit ?? p.contact_limit ?? 0

export const familyOf = (p) => p.family ?? p.name

/**
 * Rows grouped by family, in catalog order:
 * [{ key, base, tiers }] with tiers sorted by volume. `base` is the row whose
 * key is the family, or the smallest tier when the base is hidden.
 */
export function families(catalog) {
  const map = new Map()
  for (const p of catalog ?? []) {
    const key = familyOf(p)
    if (!map.has(key)) map.set(key, [])
    map.get(key).push(p)
  }
  return [...map].map(([key, rows]) => {
    const tiers = [...rows].sort((a, b) => planVolume(a) - planVolume(b))
    return { key, base: rows.find((p) => p.name === key) ?? tiers[0], tiers }
  })
}

/** One row per family - what prose, teasers and small tables list. */
export const familyBases = (catalog) => families(catalog).map((f) => f.base)

/** Every distinct volume across the catalog, ascending - the slider stops. */
export const volumeStops = (catalog) => [...new Set((catalog ?? []).map(planVolume))].sort((a, b) => a - b)

/** The smallest tier of a family that covers `volume`, or null. */
export const tierFor = (family, volume) => family.tiers.find((t) => planVolume(t) >= volume) ?? null

/** 100000 -> "100k", 1500000 -> "1.5M". */
export const shortVolume = (n) =>
  n >= 1_000_000 ? `${+(n / 1_000_000).toFixed(2)}M` : n >= 1000 ? `${+(n / 1000).toFixed(1)}k` : String(n)

/** Base rows only, for copy that lists "the plans". */
export const PLAN_BASES = { data: familyBases(PLAN_CATALOG.data), marketing: familyBases(PLAN_CATALOG.marketing) }

const freeTx = PLAN_CATALOG.data.find((p) => p.name === 'free')
const freeMkt = PLAN_CATALOG.marketing.find((p) => p.name === 'free')
const topTx = PLAN_CATALOG.data.reduce((a, b) => (b.monthly_limit > a.monthly_limit ? b : a))

// Pre-formatted numbers for prose.
export const FREE = {
  monthly: num(freeTx.monthly_limit),
  daily: num(freeTx.daily_limit),
  domains: num(freeTx.domain_limit),
  contacts: num(freeMkt.contact_limit),
  broadcasts: num(FREE_BROADCAST_CAP),
}

/** The largest self-serve monthly volume - where "talk to sales" starts. */
export const TOP_MONTHLY = num(topTx.monthly_limit)

/** The cheapest paid plan of a product, or null. */
export function cheapestPaid(kind = 'data') {
  const paid = PLAN_CATALOG[kind].filter((p) => planPrice(p) > 0)
  return paid.length ? paid.reduce((a, b) => (planPrice(b) < planPrice(a) ? b : a)) : null
}
