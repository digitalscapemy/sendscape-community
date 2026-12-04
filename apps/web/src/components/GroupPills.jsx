// Tag-style multi-select of contact groups, shared by the Contacts forms and
// the broadcast audience picker (which shows each group's size).
export default function GroupPills({ groups, selected, onToggle, showCount = false, emptyText = 'No groups yet - create them under Manage groups.' }) {
  if (groups.length === 0) {
    return <p className="text-xs text-muted">{emptyText}</p>
  }
  return (
    <div className="flex flex-wrap gap-1.5">
      {groups.map((g) => {
        const on = selected.includes(g.id)
        return (
          <button
            key={g.id}
            type="button"
            onClick={() => onToggle(g.id)}
            className={`rounded-lg border px-2.5 py-1 text-xs transition-colors ${
              on ? 'border-accent bg-accent-soft text-accent' : 'border-border text-muted hover:bg-surface'
            }`}
          >
            {g.name}
            {showCount && <span className="opacity-70"> · {g.contacts_count}</span>}
          </button>
        )
      })}
    </div>
  )
}
