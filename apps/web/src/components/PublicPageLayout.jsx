import { Link } from 'react-router-dom'
import Logo from './Logo'
import { isCloud } from '../edition'

// Shell for the small public card pages that live in core: /unsubscribe,
// /email-preferences and /invite. Dark-only with the indigo accent, like the
// marketing site and the sign-in pages (data-theme="dark" + .landing-theme
// scope the tokens to this subtree, so there is no theme toggle). The backdrop
// is the sign-in one (.auth-space / .auth-glow in index.css).
//
// Deliberately no marketing nav: the people who open an unsubscribe or
// preferences link are a customer's recipients, not Sendscape prospects.
//
// The policy pages have their own shell in the Cloud edition
// (src/cloud/components/landing/LegalShell.jsx). Core never imports from
// src/cloud, so the two stay separate.
export default function PublicCardLayout({ children }) {
  return (
    <div
      data-theme="dark"
      className="landing-theme auth-space relative isolate flex min-h-dvh flex-col overflow-hidden bg-bg"
    >
      <div aria-hidden="true" className="auth-glow pointer-events-none absolute inset-0 -z-10" />
      <header className="mx-auto flex w-full max-w-5xl justify-center px-6 pt-10 pb-2">
        <Link to="/" aria-label="Sendscape home" className="transition-opacity hover:opacity-85">
          <Logo className="h-8 w-auto text-text" />
        </Link>
      </header>

      <main className="mx-auto flex w-full max-w-[28rem] flex-1 items-center px-4 py-10">{children}</main>

      <PublicFooter />
    </div>
  )
}

// The card the pages above put their content in - the sign-in card's look.
export const publicCard =
  'w-full rounded-3xl border border-border-glass bg-surface/90 px-8 py-10 text-center shadow-[0_30px_80px_-20px_rgba(0,0,0,0.6)]'

export function PublicFooter() {
  const links = [
    { to: '/docs', label: 'Docs' },
    isCloud && { to: '/terms', label: 'Terms' },
    isCloud && { to: '/privacy', label: 'Privacy' },
    isCloud && { to: '/policies/acceptable-use', label: 'Acceptable use' },
  ].filter(Boolean)

  return (
    <footer className="mx-auto flex w-full max-w-5xl flex-wrap items-center justify-center gap-x-5 gap-y-2 px-6 py-8 text-xs text-muted">
      <span>© {new Date().getFullYear()} Sendscape</span>
      {links.map((l) => (
        <Link key={l.to} to={l.to} className="transition-colors hover:text-text">
          {l.label}
        </Link>
      ))}
    </footer>
  )
}
