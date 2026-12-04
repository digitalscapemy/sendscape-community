// Sidebar nav icons: flat 2D solid glyphs in one colour (currentColor), so
// they follow the label - muted at rest, full text on hover, accent when the
// route is current. Each has one part that moves on hover.
//
// Motion is CSS only (see .ni-icon in index.css): a part wrapped in <Mv> loops
// between rest and its "open" pose while the parent NavLink (.group) is hovered or active
// (aria-current="page"). No JS, no rAF, nothing to do on the server.
//
// Two helpers do the "cut" work a single colour needs:
//   .k  a front shape: a ring in the row's background colour is painted under
//       its fill, so it reads separate from whatever it overlaps.
//   .c  a cut line: a stroke in the row's background colour, drawn over a
//       solid shape (envelope fold, card stripe, page lines).

const n2 = (n) => Math.round(n * 100) / 100

function Svg({ className = '', children }) {
  return (
    <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" className={`ni-icon ${className}`}>
      {children}
    </svg>
  )
}

// The moving part. Pose is read from CSS vars so one rule animates them all.
// `o` is the transform origin in viewBox units.
function Mv({ tx = 0, ty = 0, r = 0, s, sx, sy, o = [12, 12], d = 0, dur, spin, children }) {
  const style = {
    '--tx': `${tx}px`,
    '--ty': `${ty}px`,
    '--r': `${r}deg`,
    '--sx': sx ?? s ?? 1,
    '--sy': sy ?? s ?? 1,
    '--o': `${o[0]}px ${o[1]}px`,
    '--d': `${d}ms`,
  }
  if (dur) style['--dur'] = `${dur}ms`
  return (
    <g className={spin ? 'ni-mv ni-spin' : 'ni-mv'} style={style}>
      {children}
    </g>
  )
}

function gearPath(cx, cy, R, r, n, hole) {
  const s = Math.PI / n
  const out = []
  for (let i = 0; i < n; i++) {
    const a = (i / n) * Math.PI * 2
    for (const [ang, rad] of [[a - 0.62 * s, r], [a - 0.36 * s, R], [a + 0.36 * s, R], [a + 0.62 * s, r]]) {
      out.push(`${n2(cx + Math.cos(ang) * rad)} ${n2(cy + Math.sin(ang) * rad)}`)
    }
  }
  return `M${out.join('L')}ZM${cx - hole} ${cy}a${hole} ${hole} 0 1 0 ${hole * 2} 0a${hole} ${hole} 0 1 0 ${-hole * 2} 0Z`
}
const GEAR = gearPath(12, 12, 10.2, 7.6, 8, 3)

// A coin seen from slightly above: top ellipse over a short band.
const coin = (y) => `M4 ${y}A8 3.2 0 0 1 20 ${y}V${y + 3}A8 3.2 0 0 1 4 ${y + 3}Z`
const rim = (y) => `M5 ${y + 0.6}A8 3.2 0 0 0 19 ${y + 0.6}`

const SHIELD = 'M12 2L20 5V11C20 16.5 16.6 20.4 12 22C7.4 20.4 4 16.5 4 11V5Z'

// ── Icons ────────────────────────────────────────────────────────────────

// Overview: four tiles; the last one pops.
export function HlOverview(props) {
  return (
    <Svg {...props}>
      <rect x={3} y={3} width={8} height={8} rx={2} />
      <rect x={13} y={3} width={8} height={8} rx={2} />
      <rect x={3} y={13} width={8} height={8} rx={2} />
      <Mv s={1.18} r={8} o={[17, 17]}>
        <rect className="k" x={13} y={13} width={8} height={8} rx={2} />
      </Mv>
    </Svg>
  )
}

// Email: an envelope; the letter rises out of it.
export function HlMail(props) {
  return (
    <Svg {...props}>
      <Mv ty={-3}>
        <path fillRule="evenodd" d="M6.5 3h11A1.5 1.5 0 0 1 19 4.5V12H5V4.5A1.5 1.5 0 0 1 6.5 3Z" />
        <path className="c" d="M8.5 6.5H15.5M8.5 9H13" />
      </Mv>
      <path className="k" d="M2 11.4L12 17.6L22 11.4V19A2 2 0 0 1 20 21H4A2 2 0 0 1 2 19Z" />
      <path className="k" d="M3.4 9.2H20.6L12 14.6Z" />
    </Svg>
  )
}

// Contacts / Users: a contact card; the card behind lifts.
export function HlContacts(props) {
  return (
    <Svg {...props}>
      <Mv tx={-1} ty={-2}>
        <rect x={2} y={2} width={14} height={15} rx={2.5} />
      </Mv>
      <rect className="k" x={7} y={6.5} width={15} height={15.5} rx={2.5} />
      <circle className="p" cx={14.5} cy={12.2} r={2.6} />
      <path className="p" d="M10.2 19.4C10.2 16.9 12.1 15.6 14.5 15.6S18.8 16.9 18.8 19.4Z" />
    </Svg>
  )
}

// Broadcasts / Announcements: a megaphone; sound pulses out of it.
export function HlBroadcast(props) {
  return (
    <Svg {...props}>
      <path d="M3 8.5H6.5L14 4V20L6.5 15.5H3A1 1 0 0 1 2 14.5V9.5A1 1 0 0 1 3 8.5Z" />
      <rect x={5} y={15} width={3} height={6} rx={1.2} />
      <path className="ni-wave s" d="M17 9.2A4 4 0 0 1 17 14.8" />
      <path className="ni-wave ni-wave-2 s" d="M19.6 6.4A8 8 0 0 1 19.6 17.6" />
    </Svg>
  )
}

// Automations: a trigger feeding two branches; one branch step lights up.
export function HlFlow(props) {
  return (
    <Svg {...props}>
      <rect x={8} y={2} width={8} height={6} rx={1.6} />
      <path className="s" d="M12 8V11.5M6.5 15V13A1.5 1.5 0 0 1 8 11.5H16A1.5 1.5 0 0 1 17.5 13V15" />
      <rect x={2.5} y={15} width={8} height={6} rx={1.6} />
      <Mv s={1.12} o={[17.5, 18]}>
        <rect x={13.5} y={15} width={8} height={6} rx={1.6} />
      </Mv>
    </Svg>
  )
}

// Domains: a globe; its meridians turn.
export function HlGlobe(props) {
  return (
    <Svg {...props}>
      <circle cx={12} cy={12} r={10} />
      <path className="c" d="M2.5 12H21.5M4.2 7.5H19.8M4.2 16.5H19.8" />
      <ellipse className="c ni-mer" cx={12} cy={12} rx={9.6} ry={9.6} />
      <ellipse className="c ni-mer ni-mer-2" cx={12} cy={12} rx={9.6} ry={9.6} />
    </Svg>
  )
}

// API Keys: a key; it turns.
export function HlKey(props) {
  return (
    <Svg {...props}>
      <Mv r={-35} o={[7.5, 12]}>
        <path
          fillRule="evenodd"
          d="M2 12a5.5 5.5 0 0 1 10.6-2H21a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1h-1v2.5a1 1 0 0 1-1 1h-1.5a1 1 0 0 1-1-1V14h-3.9A5.5 5.5 0 0 1 2 12ZM5.2 12a2.2 2.2 0 1 0 4.4 0a2.2 2.2 0 1 0-4.4 0Z"
        />
      </Mv>
    </Svg>
  )
}

// SMTP: a rack of three slabs; the top one slides out.
export function HlServer(props) {
  return (
    <Svg {...props}>
      {[16, 9.5].map((y) => (
        <g key={y}>
          <rect x={3} y={y} width={18} height={5} rx={1.5} />
          <circle className="p" cx={6.5} cy={y + 2.5} r={1} />
          <path className="c" d={`M12 ${y + 2.5}H17.5`} />
        </g>
      ))}
      <Mv tx={3}>
        <rect className="k" x={3} y={3} width={18} height={5} rx={1.5} />
        <circle className="p" cx={6.5} cy={5.5} r={1} />
        <path className="c" d="M12 5.5H17.5" />
      </Mv>
    </Svg>
  )
}

// Webhooks: a socket and a plug; the plug goes in.
export function HlWebhook(props) {
  return (
    <Svg {...props}>
      <rect x={2} y={5} width={7} height={14} rx={2} />
      <path className="c" d="M4.5 10H6.5M4.5 14H6.5" />
      <Mv tx={-2.5}>
        <rect x={10.5} y={9.2} width={3} height={1.8} rx={0.6} />
        <rect x={10.5} y={13} width={3} height={1.8} rx={0.6} />
        <rect className="k" x={13} y={7.5} width={5.5} height={9} rx={1.6} />
        <path className="s" d="M18.5 12C21 12 22 13.5 22 16V21" />
      </Mv>
    </Svg>
  )
}

// AI assistants: a large sparkle and a small one; the small one drifts up.
export function HlSparkle(props) {
  return (
    <Svg {...props}>
      <path d="M10 3L11.8 8.2L17 10L11.8 11.8L10 17L8.2 11.8L3 10L8.2 8.2Z" />
      <Mv ty={-1.5}>
        <path className="c" d="M18 14L18.8 16.2L21 17L18.8 17.8L18 20L17.2 17.8L15 17L17.2 16.2Z" />
      </Mv>
    </Svg>
  )
}

// Suppressions: a shield with a slash; it lifts and the slash draws.
export function HlShieldBan(props) {
  return (
    <Svg {...props}>
      <Mv ty={-1.5}>
        <path d={SHIELD} />
        <path className="c ni-draw" pathLength={1} d="M9 15L15 9" />
      </Mv>
    </Svg>
  )
}

// Superadmin: the shield with a tick that draws itself.
export function HlShieldCheck(props) {
  return (
    <Svg {...props}>
      <Mv ty={-1.5}>
        <path d={SHIELD} />
        <path className="c ni-draw" pathLength={1} d="M8.6 12.2L11 14.6L15.6 9.6" />
      </Mv>
    </Svg>
  )
}

// Usage & Billing: two cards; the front one slides out.
export function HlCard(props) {
  return (
    <Svg {...props}>
      <rect x={2} y={3.5} width={16} height={11} rx={2} />
      <Mv tx={2} ty={1.5}>
        <rect className="k" x={5} y={8.5} width={17} height={12} rx={2} />
        <path className="c" d="M5.5 12.3H21.5M8 17H11.5" />
      </Mv>
    </Svg>
  )
}

// My Credits: two coins; the top one rises.
export function HlCoins(props) {
  return (
    <Svg {...props}>
      <path d={coin(14)} />
      <path className="c" d={rim(14)} />
      <Mv ty={-3}>
        <path className="k" d={coin(8)} />
        <path className="c" d={rim(8)} />
      </Mv>
    </Svg>
  )
}

// Affiliate: a gift box; the lid lifts and tips.
export function HlGift(props) {
  return (
    <Svg {...props}>
      <rect x={3.5} y={12} width={17} height={9.5} rx={1.5} />
      <path className="c" d="M12 12.5V21" />
      <Mv ty={-2.5} r={-10} o={[2, 12]}>
        <path d="M12 8C9.5 3 5 4.5 7.5 8ZM12 8C14.5 3 19 4.5 16.5 8Z" />
        <rect className="k" x={2} y={7.5} width={20} height={4.5} rx={1.2} />
        <path className="c" d="M12 8V11.5" />
      </Mv>
    </Svg>
  )
}

function Person({ cx, cy, r, w, d, front }) {
  return (
    <Mv ty={-2} d={d}>
      <g className={front ? 'k' : undefined}>
        <circle cx={cx} cy={cy} r={r} />
        <path d={`M${cx - w} 21C${cx - w} ${cy + r + 5} ${cx - w / 2} ${cy + r + 1.6} ${cx} ${cy + r + 1.6}S${cx + w} ${cy + r + 5} ${cx + w} 21Z`} />
      </g>
    </Mv>
  )
}

// Team: three people; they rise in turn.
export function HlTeam(props) {
  return (
    <Svg {...props}>
      <Person cx={5.5} cy={9} r={2.4} w={4} d={0} />
      <Person cx={18.5} cy={9} r={2.4} w={4} d={140} />
      <Person cx={12} cy={7.5} r={3.2} w={5.8} d={70} front />
    </Svg>
  )
}

// Settings: a gear; it turns.
export function HlGear(props) {
  return (
    <Svg {...props}>
      <Mv r={90} dur={800} spin>
        <path fillRule="evenodd" d={GEAR} />
      </Mv>
    </Svg>
  )
}

// Vouchers: a ticket; its stub tears away.
export function HlTicket(props) {
  return (
    <Svg {...props}>
      <path d="M4 6H14V18H4A2 2 0 0 1 2 16V14A2 2 0 0 0 2 10V8A2 2 0 0 1 4 6Z" />
      <path className="c" d="M5.5 10H10.5M5.5 13.5H9" />
      <Mv tx={1.5} ty={-1} r={14} o={[15.5, 18]}>
        <path className="k" d="M15.5 6H20A2 2 0 0 1 22 8V10A2 2 0 0 0 22 14V16A2 2 0 0 1 20 18H15.5Z" />
      </Mv>
    </Svg>
  )
}

// Affiliates (admin): two links; they close the gap.
export function HlLink(props) {
  return (
    <Svg {...props}>
      <rect x={8} y={11} width={8} height={2} rx={1} />
      <Mv tx={1.5}>
        <path fillRule="evenodd" d="M6 7.5H8A4.5 4.5 0 0 1 8 16.5H6A4.5 4.5 0 0 1 6 7.5ZM6 10.5A1.5 1.5 0 0 0 6 13.5H8A1.5 1.5 0 0 0 8 10.5Z" />
      </Mv>
      <Mv tx={-1.5}>
        <path
          className="k"
          fillRule="evenodd"
          d="M16 7.5H18A4.5 4.5 0 0 1 18 16.5H16A4.5 4.5 0 0 1 16 7.5ZM16 10.5A1.5 1.5 0 0 0 16 13.5H18A1.5 1.5 0 0 0 18 10.5Z"
        />
      </Mv>
    </Svg>
  )
}

// Integrations: a patch panel; the jack lifts out.
export function HlPatch(props) {
  return (
    <Svg {...props}>
      <rect x={2} y={12.5} width={20} height={8.5} rx={2} />
      <circle className="p" cx={6.5} cy={16.75} r={1.5} />
      <circle className="p" cx={11.5} cy={16.75} r={1.5} />
      <circle className="p" cx={17} cy={16.75} r={1.5} />
      <Mv ty={-3.5}>
        <path className="s" d="M17 9C17 5 13 3 8.5 4.5" />
        <rect className="k" x={15} y={8.5} width={4} height={7.5} rx={1.2} />
      </Mv>
    </Svg>
  )
}

// Analytics: three bars; the tallest grows.
export function HlChart(props) {
  return (
    <Svg {...props}>
      <rect x={3} y={14} width={4.5} height={7} rx={1.2} />
      <rect x={9.75} y={10.5} width={4.5} height={10.5} rx={1.2} />
      <Mv sy={1.3} o={[18.75, 21]}>
        <rect x={16.5} y={9} width={4.5} height={12} rx={1.2} />
      </Mv>
    </Svg>
  )
}

// SEO: a page; a magnifier slides across it.
export function HlSearch(props) {
  return (
    <Svg {...props}>
      <rect x={3} y={2} width={13} height={17} rx={2} />
      <path className="c" d="M6 6.5H13M6 9.5H11M6 12.5H9.5" />
      <Mv tx={-3} ty={-3.5}>
        <g className="k">
          <path fillRule="evenodd" d="M11 15.5a4.5 4.5 0 1 0 9 0a4.5 4.5 0 1 0-9 0ZM13.2 15.5a2.3 2.3 0 1 0 4.6 0a2.3 2.3 0 1 0-4.6 0Z" />
          <path d="M18.2 19.6L19.6 18.2L22.4 21A1 1 0 0 1 21 22.4Z" />
        </g>
      </Mv>
    </Svg>
  )
}
