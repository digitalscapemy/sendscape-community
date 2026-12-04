import { Link } from 'react-router-dom'
import { useAuth } from '../auth/AuthContext'
import { dashboardBase } from '../lib/paths'
import { edition } from '../edition'

const pill = 'inline-flex h-11 items-center justify-center rounded-full px-5 text-[15px] font-medium transition-colors'
const primary = `${pill} bg-accent text-white hover:opacity-90`
const outline = `${pill} border border-border text-text hover:bg-surface-2`

function Plain({ children }) {
  return <main className="flex min-h-screen flex-col bg-bg">{children}</main>
}

// Any path that is not a route, a prerendered page or a CMS page. Prerendered
// to dist/404.html, which nginx serves WITH a 404 status - before this, every
// unknown URL answered 200 and bounced to /login, which search engines report
// as a soft 404. Never indexed (SeoSync and the prerender both mark it).
export default function NotFound() {
  if (edition.NotFound) return <edition.NotFound />
  return <CommunityNotFound />
}

function CommunityNotFound() {
  const { user } = useAuth()
  return (
    <Plain>
      <section className="mx-auto w-full max-w-2xl px-6 pt-24 pb-24 text-center">
        <p className="mb-3 text-xs font-semibold uppercase tracking-widest text-muted">404</p>
        <h1 className="font-display text-4xl font-bold tracking-tight text-balance text-text sm:text-5xl">
          This page does not exist
        </h1>
        <p className="mx-auto mt-4 max-w-xl text-pretty text-muted">
          The link may be old or mistyped. These are good places to pick up from.
        </p>
        <div className="mt-8 flex flex-wrap justify-center gap-3">
          {user ? (
            <Link to={dashboardBase(user)} className={primary}>
              Go to your dashboard
            </Link>
          ) : (
            <Link to="/login" className={primary}>
              Sign in
            </Link>
          )}
          <Link to="/docs" className={outline}>
            Read the docs
          </Link>
        </div>
      </section>
    </Plain>
  )
}
