import { ArrowDown, ArrowUp, ChevronsUpDown } from 'lucide-react'

// A table header cell that sorts when clicked. `sort` is { key, dir }; the
// parent owns it and does the actual sorting in onSort(column).
export default function SortableTh({ column, sort, onSort, className = '', children }) {
  const active = sort.key === column
  const Icon = !active ? ChevronsUpDown : sort.dir === 'asc' ? ArrowUp : ArrowDown

  return (
    <th
      aria-sort={active ? (sort.dir === 'asc' ? 'ascending' : 'descending') : 'none'}
      className={`px-5 py-2.5 font-medium ${className}`}
    >
      <button
        type="button"
        onClick={() => onSort(column)}
        className={`group inline-flex items-center gap-1 transition-colors hover:text-text ${active ? 'text-text' : ''}`}
      >
        {children}
        <Icon className={`h-3 w-3 shrink-0 ${active ? '' : 'opacity-40 group-hover:opacity-100'}`} aria-hidden="true" />
      </button>
    </th>
  )
}
