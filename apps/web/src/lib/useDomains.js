import { useEffect, useState } from 'react'
import api from './api'

// Shared /domains fetch. Several pages need the domain list (Domains, Overview,
// Docs, the Emails filter); a module-level promise cache serves them all from a
// single request per session. Mirrors useOverview.js.
let cached = null
let inflight = null
// Bumped by every clear. A request that started before an account switch
// carries the old number and is dropped on arrival, or it would refill the
// cache - and every consumer - with the previous account's data.
let generation = 0

function fetchDomains(force = false) {
  if (cached && !force) return Promise.resolve(cached)
  if (!inflight || force) {
    const mine = generation
    inflight = api
      .get('/domains')
      .then((r) => {
        if (mine !== generation) return fetchDomains()
        cached = r.data.data
        return cached
      })
      .catch(() => [])
    const current = inflight
    current
      .finally(() => {
        if (inflight === current) inflight = null
      })
      .catch(() => {}) // the caller sees the rejection; this side chain must not
  }
  return inflight
}

export function clearDomainsCache() {
  cached = null
  inflight = null
  generation++
}

export default function useDomains() {
  const [domains, setDomains] = useState(cached || [])

  useEffect(() => {
    let alive = true
    fetchDomains().then((d) => alive && setDomains(d))
    return () => {
      alive = false
    }
  }, [])

  return domains
}
