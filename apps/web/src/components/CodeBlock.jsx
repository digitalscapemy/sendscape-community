import { useState } from 'react'
import { Check, Copy } from 'lucide-react'

/*
  Tabbed, copy-paste code block for the in-dashboard quickstart.
  `tabs` = [{ label, code, lang }]. Monospace, token-driven so dark/light just work.
*/
export default function CodeBlock({ tabs }) {
  const [active, setActive] = useState(0)
  const [copied, setCopied] = useState(false)
  const current = tabs[active]

  function copy() {
    navigator.clipboard.writeText(current.code)
    setCopied(true)
    setTimeout(() => setCopied(false), 1200)
  }

  return (
    <div className="overflow-hidden rounded-lg border border-border bg-bg">
      <div className="flex items-center justify-between border-b border-border bg-surface px-2">
        <div className="no-scrollbar flex min-w-0 overflow-x-auto">
          {tabs.map((t, i) => (
            <button
              key={t.label}
              onClick={() => setActive(i)}
              className={`whitespace-nowrap px-3 py-2 text-xs font-medium transition-colors ${
                i === active
                  ? 'border-b-2 border-accent text-text'
                  : 'border-b-2 border-transparent text-muted hover:text-text'
              }`}
            >
              {t.label}
            </button>
          ))}
        </div>
        <button
          onClick={copy}
          className="mr-1 flex shrink-0 items-center gap-1.5 rounded-md px-2 py-1 text-xs text-muted hover:text-text"
        >
          {copied ? <Check className="h-3.5 w-3.5 text-success" /> : <Copy className="h-3.5 w-3.5" />}
          {copied ? 'Copied' : 'Copy'}
        </button>
      </div>
      <pre className="overflow-x-auto p-4 text-xs leading-relaxed">
        <code className="font-mono text-text">{current.code}</code>
      </pre>
    </div>
  )
}
