import { useCallback, useEffect, useState } from 'react'
import { ShieldCheck } from 'lucide-react'
import api from '../../lib/api'
import { Button, EmptyState, Input, Modal, PageHeader } from '../../components/ui'
import SkeletonGroup, { SkeletonTable } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import usePerPage from '../../lib/usePerPage'
import Pager from '../../components/Pager'
import TableCard, { STICKY_HEAD, ViewportPage } from '../../components/TableCard'
import LoadError from '../../components/LoadError'
import { formatDate } from '../../lib/dates'

// The PLATFORM suppression list: bounces and complaints SES reported that
// match no customer send - in practice Sendscape's own mail (receipts,
// alerts, newsletters). These stop OUR mail to the address and nothing else;
// customers' own lists live on their own Suppressions page. Lift one once
// the person's mailbox is fixed, or they will never get a receipt again.
export default function SuperadminSuppressions() {
  const [page, setPage] = useState(null)
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('superadminSuppressions', 25)
  const [search, setSearch] = useState('')
  const [lifting, setLifting] = useState(null)
  const [loadError, setLoadError] = useState(null)
  const gate = useSkeletonGate(!!page)

  const load = useCallback(() => {
    setLoadError(null)
    const params = { page: pageNum, per_page: perPage }
    if (search.trim()) params.search = search.trim()
    return api
      .get('/superadmin/suppressions', { params })
      .then((r) => setPage(r.data))
      .catch((err) => setLoadError(err))
  }, [pageNum, perPage, search])

  useEffect(() => {
    const t = setTimeout(load, search ? 300 : 0)
    return () => clearTimeout(t)
  }, [load, search])

  return (
    <ViewportPage>
      <PageHeader
        title="Platform suppressions"
        description="Addresses Sendscape's own mail bounced from or was reported by. They never affect customer sends."
      />

      <div className="mb-4">
        <Input
          value={search}
          onChange={(e) => {
            setSearch(e.target.value)
            setPageNum(1)
          }}
          placeholder="Search by address..."
          className="max-w-sm"
        />
      </div>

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
          icon={ShieldCheck}
          title={search ? 'No match' : 'No platform suppressions'}
          description={search ? 'That address is not on the platform list.' : 'Our own mail has not bounced or been reported anywhere.'}
        />
      ) : (
        <>
          <TableCard>
            <table className="w-full text-sm">
              <thead className={STICKY_HEAD}>
                <tr className="border-b border-border text-left text-xs text-muted">
                  <th className="px-5 py-2.5 font-medium">Address</th>
                  <th className="px-5 py-2.5 font-medium">Reason</th>
                  <th className="hidden px-5 py-2.5 font-medium md:table-cell">Detail</th>
                  <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Added</th>
                  <th className="px-5 py-2.5" />
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {page.data.map((s) => (
                  <tr key={s.id}>
                    <td className="max-w-[16rem] truncate px-5 py-3 font-mono text-xs text-text">{s.address}</td>
                    <td className="px-5 py-3 capitalize text-muted">{s.reason}</td>
                    <td className="hidden max-w-xs truncate px-5 py-3 text-xs text-muted md:table-cell" title={s.detail || ''}>
                      {s.detail || '-'}
                    </td>
                    <td className="hidden px-5 py-3 text-xs text-muted sm:table-cell">{formatDate(s.created_at)}</td>
                    <td className="px-5 py-3 text-right">
                      <Button size="sm" variant="ghost" onClick={() => setLifting(s)}>
                        Remove
                      </Button>
                    </td>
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
            noun={['address', 'addresses']}
          />
        </>
      )}

      <RemoveModal
        row={lifting}
        onClose={() => setLifting(null)}
        onRemoved={() => {
          setLifting(null)
          load()
        }}
      />
    </ViewportPage>
  )
}

function RemoveModal({ row, onClose, onRemoved }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  async function remove() {
    setError('')
    setBusy(true)
    try {
      await api.delete(`/superadmin/suppressions/${row.id}`)
      onRemoved()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not remove the address.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={!!row} onClose={onClose} title={`Remove ${row?.address}?`}>
      {error && <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      <p className="mb-4 text-sm text-muted">
        Sendscape will email this address again (receipts, alerts, newsletters), and it is also cleared from the mail
        provider&apos;s list. Only do this once the mailbox works - a repeat bounce or complaint hurts the platform&apos;s
        reputation.
      </p>
      <div className="flex justify-end gap-2">
        <Button variant="ghost" onClick={onClose}>
          Cancel
        </Button>
        <Button disabled={busy} onClick={remove}>
          {busy ? 'Removing...' : 'Remove'}
        </Button>
      </div>
    </Modal>
  )
}
