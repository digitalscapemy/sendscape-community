// Sidebar space artwork, shared by the customer and superadmin shells. To
// undo the branded-sidebar experiment: set SHOW_SIDEBAR_ART to false and
// remove the data-theme="dark" attributes from both shells' asides.
// Off since 2026-11-26: user removed the planet artwork; panel stays dark.
const SHOW_SIDEBAR_ART = false

// Just the generated artwork (public/sidebar-space.webp) - deliberately no
// CSS fallback: while the image loads (or if it is missing) only the flat
// panel color shows, never a stand-in drawing (user decision 2026-07-25).
export default function SidebarSpace() {
  if (!SHOW_SIDEBAR_ART) return null
  return (
    <div className="sidebar-space" aria-hidden>
      <img src="/sidebar-space.webp" alt="" />
    </div>
  )
}
