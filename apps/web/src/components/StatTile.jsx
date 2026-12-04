import { TrendingDown, TrendingUp } from 'lucide-react'
import { Card } from './ui'

// Overview stat tile: label, big number, optional delta vs the previous
// period, and a sub line ("97.4% delivery rate"). Delta direction is carried
// by icon + sign, never color alone.
//
// `icon` and `image` are still accepted (older callers pass them) but no
// longer render: the label already names the metric. `tone="danger"` or
// `"warning"` colours the value, for a figure that is actually bad.
const VALUE_TONES = { danger: 'text-danger', warning: 'text-warning' }

export default function StatTile({
  label,
  value,
  delta,
  deltaLabel,
  sub,
  invert = false,
  tone,
}) {
  // For bounces/complaints an increase is bad: invert flips the tone only.
  const up = delta > 0
  const good = invert ? !up : up
  return (
    <Card className="p-4">
      <div className="min-w-0">
        <div className="text-sm text-muted">{label}</div>
        <div className={`truncate text-2xl font-semibold ${VALUE_TONES[tone] ?? 'text-text'}`}>{value}</div>
      </div>
      <div className="mt-3 flex items-center gap-1.5 text-xs">
        {delta != null && (
          <span className={`flex items-center gap-0.5 font-medium ${good ? 'text-success' : 'text-danger'}`}>
            {up ? <TrendingUp className="h-3.5 w-3.5" /> : <TrendingDown className="h-3.5 w-3.5" />}
            {up ? '+' : ''}
            {Math.round(delta * 100)}%
          </span>
        )}
        {delta != null && deltaLabel && <span className="text-muted">{deltaLabel}</span>}
        {sub && <span className="text-muted">{sub}</span>}
      </div>
    </Card>
  )
}
