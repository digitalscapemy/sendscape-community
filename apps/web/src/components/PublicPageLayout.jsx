import { useEffect } from 'react'
import { Link, useLocation } from 'react-router-dom'
import ThemeToggle from './ThemeToggle'
import Logo from './Logo'
import { SUPPORT_EMAIL } from '../lib/snippets'

// Shared shell for the public, unauthenticated pages (/docs, /terms, /privacy).
// These render outside AppShell, so the header/footer mirror Landing's - and
// unlike inside AppShell, the window is the scroll container, so plain anchors
// and hash links work normally.
export default function PublicPageLayout({ title, subtitle, maxWidth = 'max-w-3xl', children }) {
  const { hash } = useLocation()

  // <title>, description and canonical come from SeoSync (src/lib/publicRoutes.js).
  useEffect(() => {
    if (!hash) return
    document.getElementById(hash.slice(1))?.scrollIntoView()
  }, [hash])

  return (
    <div className="grid-paper flex min-h-full flex-col bg-bg">
      <header className="mx-auto flex w-full max-w-5xl items-center justify-between px-6 py-5">
        <Link to="/" className="flex items-center gap-2">
          <Logo className="h-[22px] w-auto text-text" />
        </Link>
        <ThemeToggle />
      </header>

      <main className={`mx-auto w-full ${maxWidth} flex-1 px-6 py-10`}>
        <h1 className="text-2xl font-semibold tracking-tight text-text">{title}</h1>
        {subtitle && <p className="mt-1 text-sm text-muted">{subtitle}</p>}
        <div className="mt-8 space-y-8">{children}</div>
      </main>

      <PublicFooter />
    </div>
  )
}

export function PublicFooter() {
  return (
    <footer className="mx-auto w-full max-w-5xl px-6 py-6 text-center text-xs text-muted">
      <span>
        © {new Date().getFullYear()} Sendscape
      </span>
      <span className="mx-2">·</span>
      <Link to="/docs" className="hover:text-text">
        Docs
      </Link>
      <span className="mx-2">·</span>
      <Link to="/terms" className="hover:text-text">
        Terms
      </Link>
      <span className="mx-2">·</span>
      <Link to="/privacy" className="hover:text-text">
        Privacy
      </Link>
      <span className="mx-2">·</span>
      <Link to="/policies/acceptable-use" className="hover:text-text">
        Acceptable use
      </Link>
    </footer>
  )
}

export function Section({ id, title, children }) {
  return (
    <section id={id}>
      <h2 className="text-lg font-semibold text-text">{title}</h2>
      <div className="mt-2 space-y-3 text-sm leading-relaxed text-muted">{children}</div>
    </section>
  )
}

export function LegalList({ items }) {
  return (
    <ul className="list-disc space-y-1 pl-5">
      {items.map((item, i) => (
        <li key={i}>{item}</li>
      ))}
    </ul>
  )
}

export function SupportEmail() {
  return (
    <a href={`mailto:${SUPPORT_EMAIL}`} className="text-accent hover:underline">
      {`${SUPPORT_EMAIL}`}
    </a>
  )
}
