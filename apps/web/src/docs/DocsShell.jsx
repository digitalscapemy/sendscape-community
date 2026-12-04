import { useEffect, useRef, useState } from 'react'
import { Link, useLocation } from 'react-router-dom'
import { AlignLeft, Check, ChevronDown, Copy, ExternalLink, Menu, Search, X } from 'lucide-react'
import { useAuth } from '../auth/AuthContext'
import { dashboardBase } from '../lib/paths'
import { SITE_URL } from '../lib/snippets'
import { edition, isCloud } from '../edition'
import Logo from '../components/Logo'
import DocsSearch, { SearchButton } from './DocsSearch'
import { TABS, docDates, placement, sequence, sidebar } from './meta'
import { MethodBadge, useDocHref } from './ui'

// Docs chrome in the Resend / Mintlify shape: a slim header (logo, ⌘K search,
// account button) over a row of tabs; a flat grouped sidebar; the article with
// its group as an eyebrow and a "Copy page" menu; and on wide screens either
// an "On this page" rail or, for API pages, sticky request/response examples.
//
// Dark-only with the indigo accent, like every public page (see LandingShell).

const HEADER_H = 'top-[6.25rem]' // 56px header + 44px tab row
const MAX_W = 'mx-auto w-full max-w-[90rem]'

// "6 Nov 2026" for a YYYY-MM-DD calendar date, pinned to UTC so it never
// shifts a day with the reader's timezone.
function formatDay(value) {
  return new Date(`${value}T00:00:00Z`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
}

export default function DocsShell({ page, examples, children }) {
  const { pathname, hash } = useLocation()
  const { user } = useAuth()
  const [searchOpen, setSearchOpen] = useState(false)
  const [drawerOpen, setDrawerOpen] = useState(false)
  const articleRef = useRef(null)
  const href = useDocHref()

  const where = placement(page.id)
  const tab = where.tab
  const groups = sidebar(tab)
  const order = sequence(tab)
  const i = order.findIndex((p) => p.id === page.id)
  const prev = i > 0 ? order[i - 1] : null
  const next = i >= 0 && i < order.length - 1 ? order[i + 1] : null

  useEffect(() => {
    if (hash) document.getElementById(hash.slice(1))?.scrollIntoView()
    else window.scrollTo?.(0, 0)
    setDrawerOpen(false)
  }, [pathname, hash])

  // ⌘K / Ctrl+K and "/" open search, as on most docs sites.
  useEffect(() => {
    function onKey(e) {
      const typing = /^(INPUT|TEXTAREA|SELECT)$/.test(e.target?.tagName) || e.target?.isContentEditable
      if ((e.key === 'k' && (e.metaKey || e.ctrlKey)) || (e.key === '/' && !typing)) {
        e.preventDefault()
        setSearchOpen(true)
      }
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [])

  const accountLink = user ? (
    <Link to={dashboardBase(user)} className="cta-gradient inline-flex h-8 items-center rounded-lg px-3 text-sm font-medium">
      Dashboard
    </Link>
  ) : (
    <>
      <Link to="/login" className="hidden text-sm text-muted transition-colors hover:text-text sm:inline">
        Sign in
      </Link>
      <Link to="/register" className="cta-gradient inline-flex h-8 items-center rounded-lg px-3 text-sm font-medium">
        Get API key
      </Link>
    </>
  )

  return (
    <div data-theme="dark" className="landing-theme min-h-full bg-bg text-text">
      <a
        href="#docs-content"
        className="sr-only focus:not-sr-only focus:absolute focus:left-4 focus:top-4 focus:z-[70] focus:rounded-lg focus:bg-surface focus:px-4 focus:py-2 focus:text-sm"
      >
        Skip to content
      </a>

      <header className="sticky top-0 z-40 border-b border-border-glass bg-bg/85 backdrop-blur-md">
        <div className={`${MAX_W} flex h-14 items-center gap-3 px-4 sm:px-6 lg:px-8`}>
          <button
            type="button"
            onClick={() => setDrawerOpen(true)}
            aria-label="Open navigation"
            className="-ml-1 rounded-md p-1.5 text-muted hover:text-text lg:hidden"
          >
            <Menu className="h-5 w-5" />
          </button>
          <Link to="/" className="flex shrink-0 items-center gap-2.5" aria-label="Sendscape home">
            <Logo className="h-[18px] w-auto text-text" />
          </Link>
          <Link to={href('introduction')} className="hidden rounded-md border border-border-glass px-1.5 py-0.5 text-xs font-medium text-muted hover:text-text sm:inline">
            Docs
          </Link>

          <div className="flex flex-1 justify-center px-2">
            <SearchButton onOpen={() => setSearchOpen(true)} className="hidden w-full max-w-sm md:flex" />
          </div>

          <button
            type="button"
            onClick={() => setSearchOpen(true)}
            aria-label="Search docs"
            className="rounded-md p-1.5 text-muted hover:text-text md:hidden"
          >
            <Search className="h-5 w-5" />
          </button>
          <Link to="/contact" className="hidden text-sm text-muted transition-colors hover:text-text lg:inline">
            Support
          </Link>
          <div className="flex items-center gap-3">{accountLink}</div>
        </div>

        <nav aria-label="Documentation sections" className={`${MAX_W} no-scrollbar flex h-11 gap-6 overflow-x-auto px-4 sm:px-6 lg:px-8`}>
          {TABS.map((t) => (
            <Link
              key={t.id}
              to={href(t.home)}
              aria-current={t.id === tab ? 'page' : undefined}
              className={`flex shrink-0 items-center border-b-2 text-sm transition-colors ${
                t.id === tab ? 'border-accent font-medium text-text' : 'border-transparent text-muted hover:text-text'
              }`}
            >
              {t.label}
            </Link>
          ))}
          {/* Guides live on the Cloud site only. */}
          {isCloud && (
            <Link to="/guides" className="flex shrink-0 items-center border-b-2 border-transparent text-sm text-muted transition-colors hover:text-text">
              Guides
            </Link>
          )}
        </nav>
      </header>

      <div className={`${MAX_W} lg:flex lg:px-8`}>
        <aside className={`sticky hidden w-64 shrink-0 self-start overflow-y-auto py-8 pr-6 [scrollbar-width:thin] [scrollbar-color:var(--border-glass)_transparent] lg:block ${HEADER_H} h-[calc(100vh-6.25rem)]`}>
          <SidebarNav groups={groups} current={page.id} />
        </aside>

        <main id="docs-content" className="flex min-w-0 flex-1 gap-12 px-4 py-10 sm:px-6 lg:pr-0 lg:pl-10">
          <article ref={articleRef} className="min-w-0 flex-1 xl:max-w-3xl">
            <PageHeader page={page} group={where.group} articleRef={articleRef} />
            {children}
            <GuideLink docId={page.id} />
            <PrevNext prev={prev} next={next} />
            <DocsFooter />
          </article>

          {examples ? (
            <aside className={`sticky hidden w-[26rem] shrink-0 self-start xl:block ${HEADER_H} max-h-[calc(100vh-8rem)] space-y-4 overflow-y-auto pt-1 pb-8 [scrollbar-width:thin] [scrollbar-color:var(--border-glass)_transparent]`}>
              {examples}
            </aside>
          ) : (
            <aside className={`sticky hidden w-56 shrink-0 self-start xl:block ${HEADER_H} pt-1`}>
              <OnThisPage articleRef={articleRef} pathname={pathname} />
            </aside>
          )}
        </main>
      </div>

      {drawerOpen && (
        <div className="fixed inset-0 z-50 lg:hidden" role="dialog" aria-label="Navigation">
          <div className="absolute inset-0 bg-black/60" onClick={() => setDrawerOpen(false)} />
          <div className="absolute inset-y-0 left-0 flex w-80 max-w-[85vw] flex-col border-r border-border-glass bg-bg">
            <div className="flex h-14 items-center justify-between border-b border-border-glass px-4">
              <Logo className="h-[18px] w-auto text-text" />
              <button type="button" onClick={() => setDrawerOpen(false)} aria-label="Close navigation" className="rounded-md p-1.5 text-muted hover:text-text">
                <X className="h-5 w-5" />
              </button>
            </div>
            <div className="flex-1 overflow-y-auto px-4 py-6">
              <SidebarNav groups={groups} current={page.id} />
            </div>
          </div>
        </div>
      )}

      <DocsSearch open={searchOpen} onClose={() => setSearchOpen(false)} />
    </div>
  )
}

function SidebarNav({ groups, current }) {
  const href = useDocHref()
  return (
    <nav aria-label="Docs pages" className="space-y-7">
      {groups.map((g) => (
        <div key={g.label}>
          <p className="mb-2 px-3 text-xs font-semibold text-text">{g.label}</p>
          <ul className="space-y-0.5">
            {g.pages.map((p) => {
              const active = p.id === current
              return (
                <li key={p.id}>
                  <Link
                    to={href(p.id)}
                    aria-current={active ? 'page' : undefined}
                    className={`flex items-center gap-2 rounded-lg px-3 py-1.5 text-sm transition-colors ${
                      active ? 'bg-accent/10 font-medium text-accent' : 'text-muted hover:bg-surface/60 hover:text-text'
                    }`}
                  >
                    {p.endpoint && <MethodBadge method={p.endpoint.method} />}
                    <span className="truncate">{p.nav}</span>
                  </Link>
                </li>
              )
            })}
          </ul>
        </div>
      ))}
    </nav>
  )
}

function PageHeader({ page, group, articleRef }) {
  // The same git date as the route's updatedAt (publicRoutes.js), so the
  // visible date matches dateModified and the sitemap <lastmod>.
  const updated = docDates(page.id)?.updated
  return (
    <header className="mb-8">
      <div className="flex items-start justify-between gap-4">
        <div className="min-w-0">
          {group && <p className="mb-2 text-sm font-semibold text-accent">{group}</p>}
          <h1 className="text-3xl font-semibold tracking-tight text-balance text-text sm:text-[2.1rem]">{page.h1}</h1>
        </div>
        <CopyPageMenu page={page} articleRef={articleRef} />
      </div>
      <p className="mt-3 text-lg leading-8 text-pretty text-muted">{page.description}</p>
      {updated && (
        <p className="mt-2 text-xs text-muted">
          Last updated <time dateTime={updated}>{formatDay(updated)}</time>
        </p>
      )}
    </header>
  )
}

// "Copy page" (plain text of the article, ready to paste into an AI chat) and
// open-in-assistant links that point the assistant at this page's URL.
function CopyPageMenu({ page, articleRef }) {
  const [open, setOpen] = useState(false)
  const [copied, setCopied] = useState(false)
  const ref = useRef(null)
  const url = `${SITE_URL}/docs/${page.id}`
  const prompt = encodeURIComponent(`Read ${url} and help me with Sendscape.`)

  useEffect(() => {
    if (!open) return
    const close = (e) => !ref.current?.contains(e.target) && setOpen(false)
    document.addEventListener('mousedown', close)
    return () => document.removeEventListener('mousedown', close)
  }, [open])

  async function copy() {
    const text = `# ${page.h1}\n\nSource: ${url}\n\n${articleRef.current?.innerText || ''}`
    try {
      await navigator.clipboard.writeText(text)
      setCopied(true)
      setTimeout(() => setCopied(false), 1500)
    } catch {
      // Clipboard blocked (insecure origin, permissions) - nothing to do.
    }
    setOpen(false)
  }

  const item = 'flex w-full items-center gap-2 rounded-md px-2.5 py-2 text-left text-sm text-muted hover:bg-surface-2 hover:text-text'

  return (
    <div ref={ref} className="relative hidden shrink-0 sm:block">
      <div className="flex overflow-hidden rounded-lg border border-border-glass">
        <button type="button" onClick={copy} className="flex h-8 items-center gap-1.5 px-2.5 text-xs font-medium text-muted hover:bg-surface/60 hover:text-text">
          {copied ? <Check className="h-3.5 w-3.5 text-accent" /> : <Copy className="h-3.5 w-3.5" />}
          {copied ? 'Copied' : 'Copy page'}
        </button>
        <button
          type="button"
          onClick={() => setOpen((o) => !o)}
          aria-label="More page actions"
          aria-expanded={open}
          className="flex h-8 items-center border-l border-border-glass px-1.5 text-muted hover:bg-surface/60 hover:text-text"
        >
          <ChevronDown className="h-3.5 w-3.5" />
        </button>
      </div>
      {open && (
        <div className="absolute right-0 z-30 mt-1.5 w-56 rounded-xl border border-border-glass bg-surface p-1.5 shadow-xl">
          <button type="button" onClick={copy} className={item}>
            <Copy className="h-4 w-4" /> Copy page as text
          </button>
          <a href={`https://chatgpt.com/?q=${prompt}`} target="_blank" rel="noopener noreferrer" className={item}>
            <ExternalLink className="h-4 w-4" /> Open in ChatGPT
          </a>
          <a href={`https://claude.ai/new?q=${prompt}`} target="_blank" rel="noopener noreferrer" className={item}>
            <ExternalLink className="h-4 w-4" /> Open in Claude
          </a>
        </div>
      )}
    </div>
  )
}

// Read from the rendered h2/h3s, so a page only has to give its headings ids.
// Client-only: the prerendered HTML has the headings themselves.
function OnThisPage({ articleRef, pathname }) {
  const [headings, setHeadings] = useState([])
  const [active, setActive] = useState(null)

  useEffect(() => {
    const els = [...(articleRef.current?.querySelectorAll('h2[id], h3[id]') || [])]
    setHeadings(els.map((el) => ({ id: el.id, text: el.textContent, level: el.tagName === 'H3' ? 3 : 2 })))
    setActive(els[0]?.id || null)
    if (!els.length || typeof IntersectionObserver === 'undefined') return
    const io = new IntersectionObserver(
      (entries) => {
        const top = entries.filter((e) => e.isIntersecting).sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top)[0]
        if (top) setActive(top.target.id)
      },
      { rootMargin: '-110px 0px -65% 0px' },
    )
    els.forEach((el) => io.observe(el))
    return () => io.disconnect()
  }, [articleRef, pathname])

  if (headings.length < 2) return null

  return (
    <nav aria-label="On this page">
      <p className="mb-3 flex items-center gap-2 text-xs font-semibold text-text">
        <AlignLeft className="h-3.5 w-3.5" aria-hidden="true" /> On this page
      </p>
      <ul className="space-y-1">
        {headings.map((h) => (
          <li key={h.id}>
            <a
              href={`#${h.id}`}
              className={`block py-1 text-[13px] leading-5 transition-colors ${h.level === 3 ? 'pl-3' : ''} ${
                active === h.id ? 'font-medium text-accent' : 'text-muted hover:text-text'
              }`}
            >
              {h.text}
            </a>
          </li>
        ))}
      </ul>
    </nav>
  )
}

// The step-by-step guide that pairs with this quickstart (src/lib/guides.js).
// A plain path, not useDocHref: guides only exist on the public site.
function GuideLink({ docId }) {
  const g = edition.guideForDoc(docId)
  if (!g) return null
  return (
    <p className="mt-12 rounded-xl border border-border-glass bg-surface/60 px-5 py-4 text-sm text-muted">
      New to this setup? Follow the step-by-step{' '}
      <Link to={`/guides/${g.slug}`} className="font-medium text-accent hover:underline">
        {g.name} email guide
      </Link>{' '}
      for the full walkthrough, from domain verification to your first test send.
    </p>
  )
}

function PrevNext({ prev, next }) {
  const href = useDocHref()
  if (!prev && !next) return null
  return (
    <nav aria-label="Previous and next page" className="mt-16 flex items-center justify-between gap-4 border-t border-border-glass pt-6 text-sm">
      {prev ? (
        <Link to={href(prev.id)} className="group min-w-0">
          <span className="block text-xs text-muted">Previous</span>
          <span className="block truncate font-medium text-text group-hover:text-accent">← {prev.nav}</span>
        </Link>
      ) : (
        <span />
      )}
      {next && (
        <Link to={href(next.id)} className="group min-w-0 text-right">
          <span className="block text-xs text-muted">Next</span>
          <span className="block truncate font-medium text-text group-hover:text-accent">{next.nav} →</span>
        </Link>
      )}
    </nav>
  )
}

function DocsFooter() {
  return (
    <footer className="mt-12 flex flex-col gap-4 border-t border-border-glass pt-6 pb-4 text-xs text-muted sm:flex-row sm:items-center sm:justify-between">
      <Logo className="h-4 w-auto text-muted" />
      <div className="flex flex-wrap gap-x-5 gap-y-2">
        {/* The public site's pages exist only in Cloud. */}
        {isCloud ? (
          <>
            <Link to="/" className="hover:text-text">Home</Link>
            <Link to="/pricing" className="hover:text-text">Pricing</Link>
            <Link to="/blog" className="hover:text-text">Blog</Link>
            <Link to="/contact" className="hover:text-text">Contact</Link>
            <Link to="/terms" className="hover:text-text">Terms</Link>
            <Link to="/privacy" className="hover:text-text">Privacy</Link>
          </>
        ) : (
          <Link to="/login" className="hover:text-text">Sign in</Link>
        )}
      </div>
    </footer>
  )
}
