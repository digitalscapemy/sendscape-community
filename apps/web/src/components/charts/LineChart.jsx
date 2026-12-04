import { useEffect, useMemo, useRef, useState } from 'react'
import { formatDayShort } from '../../lib/dates'

// Hand-rolled multi-series line chart. Strokes read the validated --chart-*
// tokens via currentColor so a theme flip recolors everything with no JS. No
// CSS filter glow: a drop-shadow on an SVG stroke repaints on every hover.

const M = { top: 12, right: 20, bottom: 26, left: 40 }

// Catmull-Rom spline through the points, emitted as cubic beziers. Control
// points are clamped to each segment's vertical range so the curve can never
// overshoot the data - without this, a spike next to a zero day makes the
// line dip below the baseline (which would read as negative sends).
function smoothPath(pts) {
  if (pts.length < 2) return ''
  const clamp = (v, a, b) => Math.min(Math.max(v, Math.min(a, b)), Math.max(a, b))
  let d = `M ${pts[0][0]} ${pts[0][1]}`
  for (let i = 0; i < pts.length - 1; i++) {
    const p0 = pts[i - 1] || pts[i]
    const p1 = pts[i]
    const p2 = pts[i + 1]
    const p3 = pts[i + 2] || p2
    const c1x = p1[0] + (p2[0] - p0[0]) / 6
    const c1y = clamp(p1[1] + (p2[1] - p0[1]) / 6, p1[1], p2[1])
    const c2x = p2[0] - (p3[0] - p1[0]) / 6
    const c2y = clamp(p2[1] - (p3[1] - p1[1]) / 6, p1[1], p2[1])
    d += ` C ${c1x} ${c1y}, ${c2x} ${c2y}, ${p2[0]} ${p2[1]}`
  }
  return d
}

// Round the axis max up to a friendly 1/2/5 step so gridline labels are clean.
function niceMax(v) {
  if (v <= 4) return 4
  const mag = Math.pow(10, Math.floor(Math.log10(v)))
  for (const m of [1, 2, 4, 5, 10]) {
    if (v <= m * mag) return m * mag
  }
  return 10 * mag
}

function fmtCount(n) {
  return Math.abs(n) >= 10000 ? `${Math.round(n / 1000)}K` : n.toLocaleString()
}

// Anything under this is not a chart any more, just axes - so a filling chart
// that gets less than this renders nothing rather than a smear.
const MIN_USEFUL_H = 70

// `fill` makes the chart take whatever vertical space its parent gives it
// instead of a fixed `height`. The Overview uses it so the dashboard can be
// sized to the viewport; everything else keeps the fixed default.
// `formatLabel` / `formatValue` default to per-day labels and plain counts;
// the superadmin Sales & profit page passes month labels and RM amounts.
// Values may be negative (profit): the axis then extends below zero.
export default function LineChart({
  days,
  series,
  height = 260,
  fill = false,
  formatLabel = formatDayShort,
  formatValue = (v) => v.toLocaleString(),
}) {
  const wrapRef = useRef(null)
  const plotRef = useRef(null)
  const [width, setWidth] = useState(0)
  const [fillH, setFillH] = useState(0)
  const [hover, setHover] = useState(null)

  useEffect(() => {
    const el = wrapRef.current
    if (!el) return
    const ro = new ResizeObserver((entries) => setWidth(entries[0].contentRect.width))
    ro.observe(el)
    return () => ro.disconnect()
  }, [])

  // Second observer, only in fill mode: the plot box is flex-1 inside the
  // wrapper, so its height is whatever is left after the legend.
  useEffect(() => {
    const el = plotRef.current
    if (!fill || !el) return
    const ro = new ResizeObserver((entries) => setFillH(entries[0].contentRect.height))
    ro.observe(el)
    return () => ro.disconnect()
  }, [fill])

  // In fill mode the height is exactly what the box gives us. Do NOT clamp it
  // up to a minimum here: where the parent is height-constrained (the Overview
  // at xl) a floor would make the chart taller than its own box and put the
  // scrollbar back. The floor is CSS instead - min-h on the plot box, dropped
  // at xl - so an unconstrained column still gets a usable chart.
  const chartH = fill ? fillH : height

  const plot = useMemo(() => {
    if (!width || !days?.length || chartH < MIN_USEFUL_H) return null
    const w = width - M.left - M.right
    const h = chartH - M.top - M.bottom
    const all = series.flatMap((s) => s.values)
    const yMax = niceMax(Math.max(1, ...all))
    const low = Math.min(0, ...all)
    const yMin = low < 0 ? -niceMax(-low) : 0
    const x = (i) => M.left + (days.length === 1 ? w / 2 : (i / (days.length - 1)) * w)
    const y = (v) => M.top + h - ((v - yMin) / (yMax - yMin)) * h
    const lines = series.map((s) => ({
      ...s,
      pts: s.values.map((v, i) => [x(i), y(v)]),
    }))

    // Thin x labels to ~8 so long ranges (90-day "All time") don't collide.
    const every = Math.max(1, Math.ceil(days.length / 8))
    const ticks = [0, 0.25, 0.5, 0.75, 1].map((t) => {
      const v = yMin + (yMax - yMin) * t
      return { v: Math.round(v), yy: y(v) }
    })
    return { w, h, yMax, x, y, lines, every, ticks }
  }, [width, days, series, chartH])

  if (!days?.length) return null

  return (
    <div
      ref={wrapRef}
      className={`relative w-full ${fill ? 'flex h-full min-h-0 flex-col' : ''}`}
    >
      {/* Legend: identity is label + swatch, never color alone */}
      <div className="mb-3 flex flex-wrap items-center gap-x-4 gap-y-1">
        {series.map((s) => (
          <span key={s.key} className="flex items-center gap-1.5 text-xs text-muted">
            <span
              className="h-2 w-2 rounded-full"
              style={{ background: `var(${s.colorVar})` }}
            />
            {s.label}
          </span>
        ))}
      </div>

      {/* In fill mode this box is what gets measured: flex-1 of the wrapper,
          with a floor so it never collapses where nothing constrains it. */}
      <div
        ref={plotRef}
        className={fill ? 'min-h-[180px] flex-1 xl:min-h-0' : undefined}
      >
      {plot && (
        <svg
          width={width}
          height={chartH}
          role="img"
          aria-label={`Per-day email counts over ${days.length} days`}
          onMouseLeave={() => setHover(null)}
        >
          <defs>
            {plot.lines.map((s) => (
              <linearGradient key={s.key} id={`area-${s.key}`} x1="0" y1="0" x2="0" y2="1">
                <stop offset="0%" stopColor={`var(${s.colorVar})`} stopOpacity="0.14" />
                <stop offset="100%" stopColor={`var(${s.colorVar})`} stopOpacity="0" />
              </linearGradient>
            ))}
          </defs>

          {/* gridlines + y labels */}
          {plot.ticks.map((t) => (
            <g key={t.yy}>
              <line x1={M.left} x2={M.left + plot.w} y1={t.yy} y2={t.yy} stroke="var(--chart-grid)" />
              <text x={M.left - 8} y={t.yy + 3} textAnchor="end" fontSize="10" fill="var(--muted)">
                {fmtCount(t.v)}
              </text>
            </g>
          ))}

          {/* x labels */}
          {days.map((d, i) =>
            i % plot.every === 0 ? (
              <text
                key={d}
                x={plot.x(i)}
                y={chartH - 8}
                textAnchor="middle"
                fontSize="10"
                fill="var(--muted)"
              >
                {formatLabel(d)}
              </text>
            ) : null
          )}

          {/* area fills, then strokes on top */}
          {plot.lines.map((s) => (
            <path
              key={`a-${s.key}`}
              d={`${smoothPath(s.pts)} L ${plot.x(days.length - 1)} ${M.top + plot.h} L ${plot.x(0)} ${M.top + plot.h} Z`}
              fill={`url(#area-${s.key})`}
            />
          ))}
          {plot.lines.map((s) => (
            <path
              key={`l-${s.key}`}
              d={smoothPath(s.pts)}
              className="chart-line"
              fill="none"
              stroke="currentColor"
              strokeWidth="2"
              strokeLinecap="round"
              style={{ color: `var(${s.colorVar})` }}
            />
          ))}

          {/* hover crosshair + dots */}
          {hover != null && (
            <g>
              <line
                x1={plot.x(hover)}
                x2={plot.x(hover)}
                y1={M.top}
                y2={M.top + plot.h}
                stroke="var(--border)"
              />
              {plot.lines.map((s) => (
                <circle
                  key={`d-${s.key}`}
                  cx={s.pts[hover][0]}
                  cy={s.pts[hover][1]}
                  r="4"
                  fill={`var(${s.colorVar})`}
                  stroke="var(--surface)"
                  strokeWidth="2"
                />
              ))}
            </g>
          )}

          {/* full-height hit columns, one per day (half columns at the edges) */}
          {days.map((d, i) => {
            const col = days.length === 1 ? plot.w : plot.w / (days.length - 1)
            const x0 = Math.max(M.left, plot.x(i) - col / 2)
            const x1 = Math.min(M.left + plot.w, plot.x(i) + col / 2)
            return (
              <rect
                key={`h-${d}`}
                x={x0}
                y={M.top}
                width={x1 - x0}
                height={plot.h}
                fill="transparent"
                onMouseEnter={() => setHover(i)}
              />
            )
          })}
        </svg>
      )}
      </div>

      {/* tooltip */}
      {plot && hover != null && (
        <div
          className="pointer-events-none absolute z-10 rounded-lg border border-border bg-surface px-3 py-2 text-xs shadow-xl"
          style={{
            left: Math.min(Math.max(plot.x(hover) - 70, 0), width - 150),
            top: M.top + 30,
          }}
        >
          <div className="mb-1 font-medium text-text">{formatLabel(days[hover])}</div>
          {series.map((s) => (
            <div key={s.key} className="flex items-center justify-between gap-4">
              <span className="flex items-center gap-1.5 text-muted">
                <span className="h-2 w-2 rounded-full" style={{ background: `var(${s.colorVar})` }} />
                {s.label}
              </span>
              <span className="font-mono text-text">{formatValue(s.values[hover])}</span>
            </div>
          ))}
        </div>
      )}
    </div>
  )
}
