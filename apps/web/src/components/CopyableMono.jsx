import { useState } from 'react'
import { Check, Copy } from 'lucide-react'

// Machine data → monospace + copy-on-click. The single rule that makes a dev
// tool feel like a dev tool. Used for DNS records, keys, SMTP host/port, IDs.
export default function CopyableMono({ value, className = '', truncate = false }) {
  const [copied, setCopied] = useState(false)

  function copy() {
    navigator.clipboard.writeText(value)
    setCopied(true)
    setTimeout(() => setCopied(false), 1200)
  }

  return (
    <button
      onClick={copy}
      title="Click to copy"
      className={`group inline-flex max-w-full items-center gap-2 rounded-md border border-border bg-bg px-2.5 py-1.5 font-mono text-xs text-text hover:border-accent/50 ${className}`}
    >
      <span className={truncate ? 'truncate' : 'break-all'}>{value}</span>
      {copied ? (
        <Check className="h-3.5 w-3.5 shrink-0 text-success" />
      ) : (
        <Copy className="h-3.5 w-3.5 shrink-0 text-muted group-hover:text-accent" />
      )}
    </button>
  )
}
