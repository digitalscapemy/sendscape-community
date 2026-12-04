import { createContext, useContext } from 'react'
import { Link } from 'react-router-dom'
import { AlertTriangle, ArrowRight, Hash, Info, Lightbulb } from 'lucide-react'
import CodeBlock from '../components/CodeBlock'

// Building blocks for docs pages, Mintlify-style: anchored headings, callouts,
// numbered steps, cards, parameter lists and endpoint badges. Pages compose
// these and stay free of layout classes, so the whole docs site keeps one look.

export { CodeBlock }

// Where docs pages live (/docs). A context so a preview mount can serve the
// same pages under another prefix without any link escaping to the live docs.
export const DocsBase = createContext('/docs')

export function useDocHref() {
  const base = useContext(DocsBase)
  // The introduction IS the docs root, so it has one URL, not two.
  return (id, hash) => `${id === 'introduction' ? base : `${base}/${id}`}${hash ? `#${hash}` : ''}`
}

/** A link to another docs page (optionally a heading on it). */
export function DocLink({ to, hash, children }) {
  const href = useDocHref()
  return (
    <Link to={href(to, hash)} className="font-medium text-accent hover:underline">
      {children}
    </Link>
  )
}

// h2/h3 carry ids so an answer can be linked (/docs/api-send-email#attachments)
// and so the "On this page" rail can list them.
export function H2({ id, children }) {
  return (
    <h2 id={id} className="group mt-12 mb-4 scroll-mt-32 text-xl font-semibold tracking-tight text-text sm:text-2xl">
      <a href={`#${id}`} className="inline-flex items-center gap-2">
        {children}
        <Hash className="h-4 w-4 text-accent opacity-0 transition-opacity group-hover:opacity-100" aria-hidden="true" />
      </a>
    </h2>
  )
}

export function H3({ id, children }) {
  return (
    <h3 id={id} className="group mt-8 mb-3 scroll-mt-32 text-base font-semibold text-text sm:text-lg">
      <a href={`#${id}`} className="inline-flex items-center gap-2">
        {children}
        <Hash className="h-3.5 w-3.5 text-accent opacity-0 transition-opacity group-hover:opacity-100" aria-hidden="true" />
      </a>
    </h3>
  )
}

export function P({ children, className = '' }) {
  return <p className={`my-4 text-[15px] leading-7 text-pretty text-muted ${className}`}>{children}</p>
}

export function UL({ children }) {
  return <ul className="my-4 list-disc space-y-2 pl-5 text-[15px] leading-7 text-muted marker:text-border">{children}</ul>
}

export function OL({ children }) {
  return <ol className="my-4 list-decimal space-y-2 pl-5 text-[15px] leading-7 text-muted marker:text-muted">{children}</ol>
}

export function Code({ children }) {
  return (
    <code className="rounded-md border border-border-glass bg-surface-2 px-1.5 py-0.5 font-mono text-[0.85em] text-text">
      {children}
    </code>
  )
}

export function Strong({ children }) {
  return <strong className="font-semibold text-text">{children}</strong>
}

/** A single code sample, or several as tabs: tabs=[{label, code}]. */
export function Snippet({ tabs, code, label = 'Example' }) {
  return (
    <div className="my-5">
      <CodeBlock tabs={tabs || [{ label, code }]} />
    </div>
  )
}

const CALLOUTS = {
  note: { icon: Info, cls: 'border-sky-400/25 bg-sky-400/[0.06]', iconCls: 'text-sky-300' },
  tip: { icon: Lightbulb, cls: 'border-emerald-400/25 bg-emerald-400/[0.06]', iconCls: 'text-emerald-300' },
  warning: { icon: AlertTriangle, cls: 'border-amber-400/30 bg-amber-400/[0.07]', iconCls: 'text-amber-300' },
}

/** <Callout type="note|tip|warning">...</Callout> */
export function Callout({ type = 'note', children }) {
  const { icon: Icon, cls, iconCls } = CALLOUTS[type] || CALLOUTS.note
  return (
    <div className={`my-5 flex gap-3 rounded-xl border px-4 py-3 text-sm leading-6 text-text/90 ${cls}`}>
      <Icon className={`mt-0.5 h-4 w-4 shrink-0 ${iconCls}`} aria-hidden="true" />
      <div className="min-w-0 [&_a]:text-accent [&_a]:underline-offset-2 hover:[&_a]:underline">{children}</div>
    </div>
  )
}

/** Numbered steps joined by a vertical rule. Children are <Step title>. */
export function Steps({ children }) {
  return <ol className="my-6 [counter-reset:step]">{children}</ol>
}

// level={2} when the steps open a page before any H2, so the outline does not
// jump from the page h1 straight to h3.
export function Step({ title, level = 3, children }) {
  const Heading = level === 2 ? 'h2' : 'h3'
  return (
    <li className="relative pb-8 pl-10 [counter-increment:step] last:pb-2 before:absolute before:top-8 before:bottom-0 before:left-[13px] before:w-px before:bg-border-glass last:before:hidden">
      <span
        className="absolute top-0 left-0 flex h-7 w-7 items-center justify-center rounded-full border border-border-glass bg-surface-2 font-mono text-xs font-semibold text-text before:content-[counter(step)]"
        aria-hidden="true"
      />
      <Heading className="pt-0.5 text-[15px] font-semibold text-text">{title}</Heading>
      <div className="mt-2 text-[15px] leading-7 text-muted [&>*:first-child]:mt-0">{children}</div>
    </li>
  )
}

/** Grid of link cards. */
export function CardGroup({ cols = 2, children }) {
  return <div className={`my-6 grid gap-4 ${cols === 3 ? 'sm:grid-cols-2 lg:grid-cols-3' : 'sm:grid-cols-2'}`}>{children}</div>
}

/** A card linking to `to` (a /docs id, or an absolute path when it starts with "/"). */
export function Card({ title, to, icon: Icon, children }) {
  const docHref = useDocHref()
  const href = to?.startsWith('/') ? to : docHref(to)
  return (
    <Link
      to={href}
      className="group flex flex-col rounded-xl border border-border-glass bg-surface/40 p-5 transition-colors hover:border-accent/60 hover:bg-surface/70"
    >
      {Icon && <Icon className="mb-3 h-5 w-5 text-accent" aria-hidden="true" />}
      <span className="flex items-center justify-between gap-3 font-semibold text-text">
        {title}
        <ArrowRight className="h-4 w-4 shrink-0 text-muted transition-transform group-hover:translate-x-0.5 group-hover:text-accent" aria-hidden="true" />
      </span>
      {children && <span className="mt-1.5 text-sm leading-6 text-muted">{children}</span>}
    </Link>
  )
}

export function DocTable({ head, rows }) {
  return (
    <div className="my-5 overflow-x-auto rounded-xl border border-border-glass">
      <table className="w-full text-sm">
        <thead>
          <tr className="bg-surface-2/60 text-left">
            {head.map((h) => (
              <th key={h} scope="col" className="px-4 py-2.5 text-xs font-medium text-muted">
                {h}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {rows.map((row, i) => (
            <tr key={i}>
              {row.map((cell, j) => (
                <td
                  key={j}
                  className={`border-t border-border-glass px-4 py-2.5 align-top ${
                    j === 0 ? 'whitespace-nowrap font-mono text-xs text-text' : 'text-muted'
                  }`}
                >
                  {cell}
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}

const METHOD_CLS = {
  GET: 'bg-emerald-400/15 text-emerald-300',
  POST: 'bg-sky-400/15 text-sky-300',
  PATCH: 'bg-amber-400/15 text-amber-300',
  DELETE: 'bg-rose-400/15 text-rose-300',
}

export function MethodBadge({ method }) {
  return (
    <span className={`rounded-md px-1.5 py-0.5 font-mono text-[11px] font-bold ${METHOD_CLS[method] || 'bg-surface-2 text-text'}`}>
      {method}
    </span>
  )
}

/** The "POST /v1/emails" bar under an API page's title. */
export function Endpoint({ method, path, base }) {
  return (
    <div className="my-6 flex min-w-0 items-center gap-3 rounded-xl border border-border-glass bg-surface/40 px-3 py-2.5">
      <MethodBadge method={method} />
      <code className="min-w-0 truncate font-mono text-sm text-text">
        {base && <span className="hidden text-muted sm:inline">{base}</span>}
        {path}
      </code>
    </div>
  )
}

/**
 * One request parameter / response field, Mintlify-style:
 * name, type, required/default badges, then the description.
 */
export function Field({ name, type, required, defaultValue, children }) {
  return (
    <div className="border-b border-border-glass py-5 first:pt-2 last:border-b-0">
      <div className="flex flex-wrap items-center gap-2">
        <code className="font-mono text-sm font-semibold text-accent">{name}</code>
        {type && <span className="rounded-md bg-surface-2 px-1.5 py-0.5 font-mono text-[11px] text-muted">{type}</span>}
        {required && <span className="rounded-md bg-rose-400/10 px-1.5 py-0.5 text-[11px] font-medium text-rose-300">required</span>}
        {defaultValue !== undefined && (
          <span className="text-[11px] text-muted">
            default: <code className="font-mono">{String(defaultValue)}</code>
          </span>
        )}
      </div>
      <div className="mt-2 text-sm leading-6 text-muted [&_p]:my-2 [&>*:first-child]:mt-0">{children}</div>
    </div>
  )
}

/**
 * A titled code sample for an API page's right column ("Request",
 * "Response"): tabs=[{label, code}] or a single code string.
 */
export function ExamplePanel({ title, tabs, code, label = 'JSON' }) {
  return (
    <div>
      <p className="mb-2 text-xs font-semibold text-text">{title}</p>
      <CodeBlock tabs={tabs || [{ label, code }]} />
    </div>
  )
}

/** A titled list of <Field>s ("Body parameters", "Response"). */
export function Fields({ title, id, children }) {
  return (
    <section className="my-8">
      {title && <H2 id={id || title.toLowerCase().replace(/[^a-z0-9]+/g, '-')}>{title}</H2>}
      <div>{children}</div>
    </section>
  )
}
