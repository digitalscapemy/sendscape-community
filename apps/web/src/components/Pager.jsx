import { Button } from './ui'
import FilterDropdown from './FilterDropdown'
import { PER_PAGE_OPTIONS } from '../lib/usePerPage'

// The bar under every paginated list: the count, the "Rows per page" picker
// and Previous/Next. The picker stays on every list however short, so a tab
// with a handful of rows looks like the rest; only the pager goes when
// everything fits on one page.
// `page` is a Laravel paginator ({ current_page, last_page, total }).
// Changing the page size calls onPerPage; the caller resets to page 1.
export default function Pager({ page, perPage, onPerPage, onPage, noun = ['item', 'items'], className = '' }) {
  const [one, many] = noun
  return (
    <div className={`mt-4 flex shrink-0 flex-wrap items-center justify-between gap-3 ${className}`}>
      <div className="flex items-center gap-3">
        <span className="text-xs text-muted">
          {page.last_page > 1 ? `Page ${page.current_page} of ${page.last_page} · ` : ''}
          {page.total} {page.total === 1 ? one : many}
        </span>
        <div className="flex items-center gap-2">
          <span className="hidden text-xs text-muted sm:inline">Rows per page</span>
          <FilterDropdown
            label="Rows per page"
            side="top"
            align="left"
            value={perPage}
            onChange={onPerPage}
            options={PER_PAGE_OPTIONS.map((n) => ({ value: n, label: String(n) }))}
          />
        </div>
      </div>
      {page.last_page > 1 && (
        <div className="flex gap-2">
          <Button variant="outline" size="sm" disabled={page.current_page <= 1} onClick={() => onPage(page.current_page - 1)}>
            Previous
          </Button>
          <Button variant="outline" size="sm" disabled={page.current_page >= page.last_page} onClick={() => onPage(page.current_page + 1)}>
            Next
          </Button>
        </div>
      )}
    </div>
  )
}
