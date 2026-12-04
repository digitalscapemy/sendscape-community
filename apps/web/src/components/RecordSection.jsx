import StatusPill from './StatusPill'
import CopyableMono from './CopyableMono'

// One DNS record table (Type / Name / Value / TTL / Priority-where-relevant),
// Resend-style. Shared by the domain page's sending and receiving sections.
export default function RecordSection({ title, note, status, records }) {
  if (!records.length) return null
  const hasPriority = records.some((rec) => rec.priority != null)
  return (
    <div>
      <div className="mb-2 flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted">
        <span>
          {title}
          {note && <span className="ml-1 font-normal normal-case">({note})</span>}
        </span>
        {status && <StatusPill status={status} />}
      </div>
      <div className="overflow-x-auto rounded-lg border border-border">
        <table className="w-full min-w-[560px] text-sm">
          <thead>
            <tr className="border-b border-border bg-surface-2/60 text-left text-xs text-muted">
              <th className="px-4 py-2.5 font-medium">Type</th>
              <th className="px-4 py-2.5 font-medium">Name</th>
              <th className="w-full px-4 py-2.5 font-medium">Value</th>
              <th className="px-4 py-2.5 font-medium">TTL</th>
              {hasPriority && <th className="px-4 py-2.5 font-medium">Priority</th>}
            </tr>
          </thead>
          <tbody className="divide-y divide-border">
            {records.map((rec, i) => (
              <tr key={i}>
                <td className="px-4 py-2.5 font-mono text-xs text-text">{rec.type}</td>
                <td className="px-4 py-2.5">
                  <div className="max-w-56">
                    <CopyableMono value={rec.name} truncate />
                  </div>
                </td>
                <td className="px-4 py-2.5">
                  <div className="max-w-64">
                    <CopyableMono value={rec.value} truncate />
                  </div>
                </td>
                <td className="px-4 py-2.5 text-xs text-muted">Auto</td>
                {hasPriority && (
                  <td className="px-4 py-2.5 font-mono text-xs text-text">
                    {rec.priority != null ? rec.priority : ''}
                  </td>
                )}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  )
}
