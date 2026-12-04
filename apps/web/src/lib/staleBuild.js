import { lazy } from 'react'

// A deploy replaces every hashed chunk in /assets. A tab opened before it is
// still running the OLD index, so the first navigation to a not-yet-loaded
// page asks for a chunk that no longer exists (404) and the import throws
// "Failed to fetch dynamically imported module". The cure is a full reload,
// which fetches the new index.html (served no-cache) and its new chunks.
//
// Guarded so a chunk that is genuinely broken in the NEW build cannot loop:
// at most one automatic reload per RELOAD_WINDOW_MS; after that the error
// surfaces to the ErrorBoundary as before.

const KEY = 'ss_stale_build_reload'
const RELOAD_WINDOW_MS = 30_000

export function isChunkLoadError(error) {
  const message = String(error?.message || error || '')
  return (
    /Failed to fetch dynamically imported module/i.test(message) || // Chrome
    /error loading dynamically imported module/i.test(message) || // Firefox
    /Importing a module script failed/i.test(message) || // Safari
    /Unable to preload CSS/i.test(message) ||
    error?.name === 'ChunkLoadError'
  )
}

/** Reloads the page unless we already did so moments ago. Returns whether it did. */
export function reloadForNewBuild() {
  try {
    const last = Number(sessionStorage.getItem(KEY) || 0)
    if (Date.now() - last < RELOAD_WINDOW_MS) return false
    sessionStorage.setItem(KEY, String(Date.now()))
  } catch {
    // No sessionStorage (privacy mode): reload anyway - without a guard a
    // loop is possible, but only if the fresh build is itself broken.
  }
  window.location.reload()
  return true
}

/** React.lazy that reloads into the new build when its chunk has been deployed away. */
export function lazyPage(factory) {
  return lazy(() =>
    factory().catch((error) => {
      if (isChunkLoadError(error) && reloadForNewBuild()) {
        // Keep Suspense showing its fallback until the reload takes over.
        return new Promise(() => {})
      }
      throw error
    }),
  )
}
