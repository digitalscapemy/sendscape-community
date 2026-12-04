import { useLayoutEffect, useRef } from 'react'
import { Card } from './ui'

// Listing pages fill the viewport on md+ and scroll only inside their list,
// so the page header, filters and pager stay on screen; phones scroll the
// page as usual. The pieces:
//
//   <ViewportPage>              page root; Shell caps its box at h-full when
//                               it sees data-fit-viewport
//     ...header, filters...     (shrink-0 by default)
//     <TableCard>               the list; grows into the leftover height
//       <table> with <thead className={STICKY_HEAD}>
//     <Pager />
//
// Anything between ViewportPage and TableCard that wraps the card (a tab
// panel, a fragment's parent div) needs FILL_CLASS too, or the height chain
// breaks and the page scrolls as a whole again.

export const FILL_CLASS = 'flex flex-col md:min-h-0 md:flex-1'

// The header row stays put while the body scrolls; it needs its own fill so
// rows do not show through it.
export const STICKY_HEAD = 'sticky top-0 z-10 bg-surface'

export function ViewportPage({ className = '', children }) {
  return (
    <div data-fit-viewport className={`${FILL_CLASS} ${className}`}>
      {children}
    </div>
  )
}

// The card + its scroll pane. The scrollbar track is inset by the sticky
// header's measured height, so the bar starts under the header row, and the
// pane's background paints the header's fill and bottom border across that
// strip so the gutter beside the header matches it (a scroll container's own
// background does not scroll, so the strip stays under the sticky row).
// Measured rather than hard-coded, because headers differ between pages.
// The header is the first <thead>, or an element marked data-sticky-header
// for lists that are not tables.
export default function TableCard({ className = '', children }) {
  const paneRef = useRef(null)

  // No deps: the children can swap tables (tabs, empty -> rows), and the
  // header to measure must follow. Each run only reads one element.
  useLayoutEffect(() => {
    const pane = paneRef.current
    const head = pane?.querySelector('[data-sticky-header], thead')
    if (!head) return undefined
    const apply = () => {
      const style = getComputedStyle(head)
      pane.style.setProperty('--scrollbar-inset-top', `${head.offsetHeight}px`)
      pane.style.setProperty('--head-fill', style.backgroundColor)
    }
    apply()
    const ro = new ResizeObserver(apply)
    ro.observe(head)
    return () => ro.disconnect()
  })

  return (
    <Card className={`flex flex-col overflow-hidden md:min-h-0 md:flex-1 ${className}`}>
      <div
        ref={paneRef}
        className="thin-scrollbar overflow-x-auto [background:linear-gradient(var(--head-fill,transparent)_0_calc(var(--scrollbar-inset-top,0px)-1px),var(--border)_calc(var(--scrollbar-inset-top,0px)-1px)_var(--scrollbar-inset-top,0px),transparent_var(--scrollbar-inset-top,0px))] md:min-h-0 md:flex-1 md:overflow-y-auto"
      >
        {children}
      </div>
    </Card>
  )
}
