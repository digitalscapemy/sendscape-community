import { useEffect, useState } from 'react'
import api from './api'

// Shared /overview fetch. The shell's PlanWidget and the Overview page both
// need this data; a module-level promise cache makes sure a single request
// serves every consumer per session (refresh() forces a new one).
let cached = null
let inflight = null
// Bumped by every clear. A request that started before an account switch
// carries the old number and is dropped on arrival, or it would refill the
// cache - and every consumer - with the previous account's data.
let generation = 0

function fetchOverview(force = false) {
  if (cached && !force) return Promise.resolve(cached)
  if (!inflight || force) {
    const mine = generation
    inflight = api
      .get('/overview')
      .then((r) => {
        if (mine !== generation) return fetchOverview()
        cached = r.data.data
        return cached
      })
    const current = inflight
    current
      .finally(() => {
        if (inflight === current) inflight = null
      })
      .catch(() => {}) // the caller sees the rejection; this side chain must not
  }
  return inflight
}

export function clearOverviewCache() {
  cached = null
  inflight = null
  generation++
}

export default function useOverview() {
  const [data, setData] = useState(cached)

  useEffect(() => {
    let alive = true
    fetchOverview().then((d) => alive && setData(d))
    return () => {
      alive = false
    }
  }, [])

  const refresh = () => fetchOverview(true).then((d) => setData(d))

  return { data, refresh }
}
