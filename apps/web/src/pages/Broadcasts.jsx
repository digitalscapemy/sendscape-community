import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { dash } from '../lib/paths'
import { useAuth } from '../auth/AuthContext'
import { Megaphone, Plus } from 'lucide-react'
import api from '../lib/api'
import { Button, EmptyState, PageHeader } from '../components/ui'
import SkeletonGroup, { SkeletonTable } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import { formatDate, formatDateTimeShort } from '../lib/dates'
import StatusPill from '../components/StatusPill'
import LoadError from '../components/LoadError'
import usePerPage from '../lib/usePerPage'
import Pager from '../components/Pager'
import TableCard, { STICKY_HEAD, ViewportPage } from '../components/TableCard'

// Broadcast lifecycle mapped onto existing StatusPill tones.
export const BROADCAST_PILL = {
  draft: { status: 'draft', label: 'Draft' },
  scheduled: { status: 'accepted', label: 'Scheduled' },
  sending: { status: 'pending', label: 'Sending' },
  paused: { status: 'paused', label: 'Paused' },
  sent: { status: 'delivered', label: 'Sent' },
  failed: { status: 'failed', label: 'Failed' },
}

export default function Broadcasts() {
  const { user, account } = useAuth()
  const navigate = useNavigate()
  const [page, setPage] = useState(null)
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('broadcasts', 25)
  const [loadError, setLoadError] = useState(null)
  const gate = useSkeletonGate(!!page)

  function load() {
    setLoadError(null)
    api
      .get('/broadcasts', { params: { page: pageNum, per_page: perPage } })
      .then((r) => setPage(r.data))
      .catch(setLoadError)
  }
  useEffect(load, [pageNum, perPage])

  return (
    // On md+ only the table scrolls; the header and pager stay on screen.
    <ViewportPage>
      <PageHeader
        title="Broadcasts"
        action={
          <Button onClick={() => navigate(dash(account, '/broadcasts/new'))}>
            <Plus className="h-4 w-4" /> New broadcast
          </Button>
        }
      />

      {loadError && !page ? (
        <LoadError error={loadError} onRetry={load} />
      ) : !gate.ready ? (
        gate.showSkeleton && (
          <SkeletonGroup>
            <SkeletonTable cols={4} rows={6} />
          </SkeletonGroup>
        )
      ) : page.data.length === 0 ? (
        <EmptyState
          icon={Megaphone}
          title="No broadcasts yet"
          description="Write your first broadcast and send it to your contacts."
          action={
            <Button onClick={() => navigate(dash(account, '/broadcasts/new'))}>
              <Plus className="h-4 w-4" /> New broadcast
            </Button>
          }
        />
      ) : (
        <>
          <TableCard>
            <table className="w-full text-sm">
              <thead className={STICKY_HEAD}>
                <tr className="border-b border-border text-left text-xs text-muted">
                  <th className="px-5 py-2.5 font-medium">Subject</th>
                  <th className="px-5 py-2.5 font-medium">Status</th>
                  <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Recipients</th>
                  <th className="hidden px-5 py-2.5 font-medium md:table-cell">Created</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {page.data.map((row) => (
                  <tr
                    key={row.id}
                    onClick={() => navigate(dash(account, `/broadcasts/${row.id}`))}
                    className="cursor-pointer hover:bg-surface-2"
                  >
                    <td className="max-w-xs truncate px-5 py-3 text-text">{row.subject || '(no subject)'}</td>
                    <td className="px-5 py-3">
                      <StatusPill {...(BROADCAST_PILL[row.status] || { status: row.status })} />
                    </td>
                    <td className="hidden px-5 py-3 text-xs text-muted sm:table-cell">
                      {row.status === 'draft'
                        ? '-'
                        : row.status === 'scheduled'
                          ? `Scheduled ${formatDateTimeShort(row.scheduled_at)}`
                        : row.status === 'sending' && row.total_recipients === 0
                          ? 'Preparing…' // audience snapshot not done - "0/0" reads as stuck
                          : `${row.sent_count}/${row.total_recipients}`}
                    </td>
                    <td className="hidden px-5 py-3 text-xs text-muted md:table-cell">{formatDate(row.created_at)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </TableCard>

          <Pager
            page={page}
            perPage={perPage}
            onPerPage={(v) => { setPerPage(v); setPageNum(1) }}
            onPage={setPageNum}
            noun={['broadcast', 'broadcasts']}
          />
        </>
      )}
    </ViewportPage>
  )
}
