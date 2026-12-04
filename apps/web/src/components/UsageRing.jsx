// SVG progress ring for monthly usage. Gradient accent arc on a soft track;
// warning/danger tones take over at the same thresholds as QuotaBar.
export default function UsageRing({ used, limit, size = 96 }) {
  const pct = limit > 0 ? Math.min(100, Math.round((used / limit) * 100)) : 0
  const r = size / 2 - 7
  const c = 2 * Math.PI * r
  const tone = pct >= 100 ? 'var(--danger)' : pct >= 80 ? 'var(--warning)' : null

  return (
    <div className="relative" style={{ width: size, height: size }}>
      <svg width={size} height={size} className="-rotate-90">
        <defs>
          <linearGradient id="usage-ring-grad" x1="0" y1="0" x2="1" y2="1">
            <stop offset="0%" stopColor="#a5b4fc" />
            <stop offset="100%" stopColor="var(--accent)" />
          </linearGradient>
        </defs>
        <circle cx={size / 2} cy={size / 2} r={r} fill="none" stroke="var(--surface-2)" strokeWidth="7" />
        <circle
          cx={size / 2}
          cy={size / 2}
          r={r}
          fill="none"
          stroke={tone || 'url(#usage-ring-grad)'}
          strokeWidth="7"
          strokeLinecap="round"
          strokeDasharray={c}
          strokeDashoffset={c * (1 - pct / 100)}
          className="transition-[stroke-dashoffset] duration-700"
        />
      </svg>
      <div className="absolute inset-0 flex items-center justify-center font-mono text-sm font-semibold text-text">
        {pct}%
      </div>
    </div>
  )
}
