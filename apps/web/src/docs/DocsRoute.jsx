import { useEffect, useState } from 'react'
import { Navigate, useLocation, useParams } from 'react-router-dom'
import api from '../lib/api'
import { useAuth } from '../auth/AuthContext'
import NotFound from '../pages/NotFound'
import DocsShell from './DocsShell'
import { DocsBase } from './ui'
import { doc } from './meta'
import { editionDocLoaders } from '../edition'

// /docs and /docs/<id>. Each page body is src/docs/pages/<id>.jsx:
//   export default function Body({ fromDomain, smtpUsername }) - the article
//   export function Examples(ctx)                               - optional; API
//     pages put their request/response samples here, shown in the sticky
//     right column on wide screens and inline on narrow ones.
// Lazy glob: one small chunk per body, so the marketing pages no longer ship
// ~180 kB of docs. The body must still be in memory BEFORE the first render -
// main.jsx and the prerender both await loadDocBody(docIdFromPath(url)) first
// (the client re-renders over the prerendered HTML rather than hydrating, so
// an empty first render would flash). Navigating between docs pages is covered
// by warming every body once a docs page is open.
const LOADERS = {
  ...Object.fromEntries(
    Object.entries(import.meta.glob('./pages/*.jsx')).map(([path, load]) => [path.match(/([^/]+)\.jsx$/)[1], load]),
  ),
  // An edition can replace a page body (Cloud: plans on the quotas page).
  ...editionDocLoaders,
}
const LOADED = {}

export function hasBody(id) {
  return !!LOADERS[id]
}

/** Load one body into memory; resolves null for an unknown id. Never rejects. */
export function loadDocBody(id) {
  if (LOADED[id]) return Promise.resolve(LOADED[id])
  if (!LOADERS[id]) return Promise.resolve(null)
  return LOADERS[id]()
    .then((mod) => (LOADED[id] = mod))
    .catch(() => null)
}

/** '/docs' -> 'introduction', '/docs/webhooks' -> 'webhooks', other paths -> null. */
export function docIdFromPath(pathname) {
  const m = /^\/docs(?:\/([^/]+))?\/?$/.exec(pathname)
  return m ? m[1] || 'introduction' : null
}

let warmed = false
function warmAllBodies() {
  if (warmed || typeof window === 'undefined') return
  warmed = true
  const run = () => Object.keys(LOADERS).forEach(loadDocBody)
  if ('requestIdleCallback' in window) window.requestIdleCallback(run, { timeout: 4000 })
  else setTimeout(run, 1500)
}

// Personalise snippets with the reader's own verified domain and SMTP
// username. Public pages: skip the calls when logged out (both would 401).
function useDocsContext() {
  const { user } = useAuth()
  const [domains, setDomains] = useState([])
  const [creds, setCreds] = useState([])

  useEffect(() => {
    if (!user) return
    api.get('/domains').then((r) => setDomains(r.data.data)).catch(() => {})
    api.get('/smtp-credentials').then((r) => setCreds(r.data.data)).catch(() => {})
  }, [user])

  return {
    fromDomain: domains.find((d) => d.verification_status === 'verified')?.domain || 'yourdomain.com',
    smtpUsername: creds[0]?.username || 'YOUR_SMTP_USERNAME',
  }
}

export default function DocsRoute({ base = '/docs' }) {
  const { slug } = useParams()
  const { hash } = useLocation()
  const ctx = useDocsContext()
  const id = slug || 'introduction'
  const [, setLoadedId] = useState(null)

  useEffect(() => {
    warmAllBodies()
    if (!LOADED[id] && LOADERS[id]) loadDocBody(id).then(() => setLoadedId(id))
  }, [id])

  // The docs were once one page of anchors: /docs#webhooks -> /docs/webhooks.
  if (!slug && hash && doc(hash.slice(1))) return <Navigate to={`${base}/${hash.slice(1)}`} replace />

  // /docs/introduction is the same page as /docs - keep one URL.
  if (slug === 'introduction') return <Navigate to={base} replace />

  const page = doc(id)
  if (!page || !LOADERS[id]) return <NotFound />

  const mod = LOADED[id]
  // Only reachable on in-app navigation before the warm-up finished: keep the
  // shell (header, sidebar, title) and fill the body a moment later.
  if (!mod?.default)
    return (
      <DocsBase.Provider value={base}>
        <DocsShell page={page} examples={null}>
          <div className="space-y-3" aria-busy="true">
            <div className="h-4 w-11/12 animate-pulse rounded bg-surface" />
            <div className="h-4 w-4/5 animate-pulse rounded bg-surface" />
            <div className="h-4 w-2/3 animate-pulse rounded bg-surface" />
          </div>
        </DocsShell>
      </DocsBase.Provider>
    )

  const Body = mod.default
  const Examples = mod.Examples

  return (
    <DocsBase.Provider value={base}>
    <DocsShell page={page} examples={Examples ? <Examples {...ctx} /> : null}>
      <Body {...ctx} />
      {/* Below xl the right column is hidden, so the samples follow the text. */}
      {Examples && (
        <div className="mt-10 space-y-4 xl:hidden">
          <Examples {...ctx} />
        </div>
      )}
    </DocsShell>
    </DocsBase.Provider>
  )
}
