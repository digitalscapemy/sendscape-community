import { Card } from './ui'

// Skeleton loading placeholders. Shapes are bg-surface-2 blocks pulsing via
// Tailwind's animate-pulse; compose them to mirror the page being loaded so
// content lands without layout shift. Always decorative: aria-hidden, and a
// single pulsing wrapper keeps all blocks in sync.

export function Skeleton({ className = '' }) {
  return <div className={`rounded-md bg-surface-2 ${className}`} />
}

export function SkeletonCircle({ className = 'h-8 w-8' }) {
  return <div className={`rounded-full bg-surface-2 ${className}`} />
}

export function SkeletonText({ lines = 3, widths = ['w-3/4', 'w-full', 'w-2/3'] }) {
  return (
    <div className="space-y-2">
      {Array.from({ length: lines }, (_, i) => (
        <Skeleton key={i} className={`h-3 ${widths[i % widths.length]}`} />
      ))}
    </div>
  )
}

// Mirrors PageHeader: title + description, optional action button block.
export function SkeletonPageHeader({ action = false, description = true }) {
  return (
    <div className="mb-6 flex items-start justify-between gap-4">
      <div className="min-w-0 flex-1">
        <Skeleton className="h-6 w-44" />
        {description && <Skeleton className="mt-2 h-3.5 w-64 max-w-full" />}
      </div>
      {action && <Skeleton className="h-10 w-32 shrink-0 rounded-lg" />}
    </div>
  )
}

// Mirrors the <Card><ul divide-y> list pages (Domains, ApiKeys, ...).
export function SkeletonList({ rows = 4 }) {
  return (
    <Card>
      <ul className="divide-y divide-border">
        {Array.from({ length: rows }, (_, i) => (
          <li key={i} className="flex items-center gap-3 px-5 py-4">
            <SkeletonCircle className="h-8 w-8" />
            <div className="min-w-0 flex-1 space-y-2">
              <Skeleton className="h-3.5 w-40 max-w-[60%]" />
              <Skeleton className="h-3 w-56 max-w-[80%]" />
            </div>
            <Skeleton className="h-6 w-16 rounded-full" />
          </li>
        ))}
      </ul>
    </Card>
  )
}

// Mirrors table pages: header strip + divided rows of col blocks.
export function SkeletonTable({ cols = 4, rows = 6 }) {
  return (
    <Card>
      <div className="flex gap-6 border-b border-border px-5 py-3">
        {Array.from({ length: cols }, (_, i) => (
          <Skeleton key={i} className="h-3 w-20" />
        ))}
      </div>
      <ul className="divide-y divide-border">
        {Array.from({ length: rows }, (_, r) => (
          <li key={r} className="flex items-center gap-6 px-5 py-4">
            {Array.from({ length: cols }, (_, c) => (
              <Skeleton key={c} className={`h-3.5 ${c === 0 ? 'w-40 max-w-[30%]' : 'w-24 max-w-[18%]'}`} />
            ))}
          </li>
        ))}
      </ul>
    </Card>
  )
}

// Mirrors the StatTile grid on the overviews.
export function SkeletonStatCards({ count = 4, className = 'grid-cols-1 sm:grid-cols-2 lg:grid-cols-4' }) {
  return (
    <div className={`grid gap-4 ${className}`}>
      {Array.from({ length: count }, (_, i) => (
        <Card key={i} className="p-4">
          <div className="flex items-center gap-3">
            <Skeleton className="h-9 w-9 rounded-xl" />
            <Skeleton className="h-3.5 w-20" />
          </div>
          <Skeleton className="mt-3 h-7 w-24" />
          <Skeleton className="mt-2 h-3 w-28" />
        </Card>
      ))}
    </div>
  )
}

// Mirrors form cards (Integrations, connection settings, user detail).
export function SkeletonFormCard({ fields = 3 }) {
  return (
    <Card className="p-5">
      <Skeleton className="mb-4 h-4 w-36" />
      <div className="space-y-4">
        {Array.from({ length: fields }, (_, i) => (
          <div key={i}>
            <Skeleton className="mb-1.5 h-3 w-24" />
            <Skeleton className="h-10 w-full rounded-lg" />
          </div>
        ))}
      </div>
    </Card>
  )
}

// Wrapper that pulses everything inside in sync. Use one per skeleton tree.
export default function SkeletonGroup({ className = '', children }) {
  return (
    <div className={`animate-pulse ${className}`} aria-hidden="true">
      {children}
    </div>
  )
}
