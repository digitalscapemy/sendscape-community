import { useEffect, useRef, useState } from 'react'

// Skeleton timing gate: the skeleton ALWAYS shows and is held for at least
// `minDuration` ms, even when the API answers instantly - it's a deliberate
// visual beat, not just a slow-network fallback (user decision 2026-07-25).
//
// `delay` > 0 opts back into skip-on-fast-load behavior (render nothing for
// the first `delay` ms and skip the skeleton if data arrives in time); the
// default is 0 = skeleton from the first frame.
//
// Usage:
//   const gate = useSkeletonGate(!!data)
//   if (!gate.ready) return gate.showSkeleton ? <SkeletonGroup>...</> : null
export default function useSkeletonGate(loaded, { delay = 0, minDuration = 600 } = {}) {
  const [phase, setPhase] = useState(loaded ? 'done' : delay === 0 ? 'skeleton' : 'idle')
  const shownAt = useRef(Date.now())

  useEffect(() => {
    if (loaded) {
      if (phase === 'idle') {
        setPhase('done')
      } else if (phase === 'skeleton') {
        const remaining = minDuration - (Date.now() - shownAt.current)
        if (remaining <= 0) {
          setPhase('done')
        } else {
          const t = setTimeout(() => setPhase('done'), remaining)
          return () => clearTimeout(t)
        }
      }
    } else {
      if (phase === 'done') {
        // Data was cleared (e.g. a hard refetch) - re-arm the gate.
        shownAt.current = Date.now()
        setPhase(delay === 0 ? 'skeleton' : 'idle')
      } else if (phase === 'idle') {
        const t = setTimeout(() => {
          shownAt.current = Date.now()
          setPhase('skeleton')
        }, delay)
        return () => clearTimeout(t)
      }
    }
  }, [loaded, phase, delay, minDuration])

  return { ready: phase === 'done', showSkeleton: phase === 'skeleton' }
}
