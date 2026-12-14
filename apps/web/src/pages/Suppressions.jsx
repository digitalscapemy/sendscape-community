import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { Download, Plus, ShieldBan, Trash2, Upload } from 'lucide-react'
import api from '../lib/api'
import { useAuth } from '../auth/AuthContext'
import { Button, EmptyState, Field, Input, Modal, PageHeader } from '../components/ui'
import SkeletonGroup, { SkeletonList, SkeletonPageHeader } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import LoadError from '../components/LoadError'
import usePerPage from '../lib/usePerPage'
import Pager from '../components/Pager'
import TableCard, { ViewportPage } from '../components/TableCard'
import { formatDate } from '../lib/dates'

const REASON_LABEL = { bounce: 'Bounced', complaint: 'Complaint', manual: 'Manual' }

// Shared by both tabs: the browser downloads a file behind the bearer token,
// so a plain <a href> is not enough.
async function downloadCsv(path, filename, setBusy) {
  setBusy(true)
  try {
    const { data } = await api.get(path, { responseType: 'blob' })
    const url = URL.createObjectURL(data)
    const a = document.createElement('a')
    a.href = url
    a.download = filename
    a.click()
    URL.revokeObjectURL(url)
  } finally {
    setBusy(false)
  }
}

/**
 * Two tabs on one page (2026-12-05): the suppression list itself, and the
 * hard-bounced addresses from the last 30 days - the list the pause and review
 * emails send customers to clean before appealing. URL-backed (?tab=bounced).
 */
export default function Suppressions() {
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') === 'bounced' ? 'bounced' : 'suppressed'
  const setTab = (t) => setParams(t === 'bounced' ? { tab: 'bounced' } : {}, { replace: true })

  return (
    <div>
      <div className="mb-4 inline-flex rounded-lg border border-border bg-surface p-1 text-sm">
        {[
          ['suppressed', 'Suppressed'],
          ['bounced', 'Bounced (30 days)'],
        ].map(([key, label]) => (
          <button
            key={key}
            type="button"
            onClick={() => setTab(key)}
            className={`rounded-md px-3 py-1.5 font-medium transition ${
              tab === key ? 'bg-accent-soft text-accent' : 'text-muted hover:text-text'
            }`}
          >
            {label}
          </button>
        ))}
      </div>
      {tab === 'bounced' ? <BouncedAddresses /> : <SuppressedAddresses />}
    </div>
  )
}

function BouncedAddresses() {
  const [page, setPage] = useState(null)
  const [loadError, setLoadError] = useState(null)
  const [exporting, setExporting] = useState(false)
  const gate = useSkeletonGate(!!page)

  function load() {
    setLoadError(null)
    api.get('/bounces').then((r) => setPage(r.data)).catch(setLoadError)
  }
  useEffect(load, [])

  if (loadError && !page) return <LoadError error={loadError} onRetry={load} />

  if (!gate.ready) {
    return !gate.showSkeleton ? null : (
      <SkeletonGroup>
        <SkeletonPageHeader action />
        <SkeletonList rows={4} />
      </SkeletonGroup>
    )
  }

  return (
    <div>
      <PageHeader
        title="Bounced addresses"
        description={`Addresses that hard-bounced in the last ${page.window_days} days. They count against your bounce rate. Remove them from your list before you send again or appeal a pause.`}
        action={
          <Button
            variant="outline"
            size="sm"
            disabled={exporting || page.total === 0}
            onClick={() => downloadCsv('/bounces/export.csv', `bounced-addresses-${new Date().toISOString().slice(0, 10)}.csv`, setExporting)}
          >
            <Download className="h-4 w-4" /> {exporting ? 'Exporting…' : 'Export CSV'}
          </Button>
        }
      />

      {page.total === 0 ? (
        <EmptyState
          icon={ShieldBan}
          title="No hard bounces"
          description={`Nothing hard-bounced in the last ${page.window_days} days. Soft bounces (a full inbox) are not listed.`}
        />
      ) : (
        <>
          <p className="mb-3 text-sm text-muted">
            {page.total} address{page.total === 1 ? '' : 'es'}
            {page.total > page.data.length && ` · showing the latest ${page.data.length} - download the CSV for all`}
          </p>
          <TableCard>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="text-left text-xs uppercase text-muted">
                  <tr>
                    <th className="px-5 py-3 font-medium">Address</th>
                    <th className="px-5 py-3 font-medium">Type</th>
                    <th className="px-5 py-3 font-medium">Bounces</th>
                    <th className="px-5 py-3 font-medium">Last bounce</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border">
                  {page.data.map((b) => (
                    <tr key={b.address}>
                      <td className="px-5 py-3 font-mono text-text">{b.address}</td>
                      <td className="px-5 py-3 text-muted">{b.bounce_sub_type || b.bounce_type || 'Hard bounce'}</td>
                      <td className="px-5 py-3 text-text">{b.bounces}</td>
                      <td className="px-5 py-3 text-muted">{b.last_bounced_at ? formatDate(b.last_bounced_at) : '-'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </TableCard>
        </>
      )}
    </div>
  )
}

function SuppressedAddresses() {
  const [page, setPage] = useState(null)
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('suppressions', 50)
  const [open, setOpen] = useState(false)
  const [address, setAddress] = useState('')
  const [busy, setBusy] = useState(false)
  const [importOpen, setImportOpen] = useState(false)
  const [importText, setImportText] = useState('')
  const [importResult, setImportResult] = useState(null)
  const [exporting, setExporting] = useState(false)
  const [loadError, setLoadError] = useState(null)
  const [actionError, setActionError] = useState('')
  const gate = useSkeletonGate(!!page)
  const { can } = useAuth()
  const canWrite = can('suppressions.write')

  function load() {
    setLoadError(null)
    api
      .get('/suppressions', { params: { page: pageNum, per_page: perPage } })
      .then((r) => setPage(r.data))
      .catch(setLoadError)
  }
  useEffect(load, [pageNum, perPage])

  // Removing the last address on a later page leaves it empty; step back to
  // the new last page rather than showing the empty state.
  useEffect(() => {
    if (page && page.data.length === 0 && page.current_page > 1) setPageNum(page.last_page)
  }, [page])

  async function add(e) {
    e.preventDefault()
    setBusy(true)
    setActionError('')
    try {
      await api.post('/suppressions', { address })
      setAddress('')
      setOpen(false)
      load()
    } catch (err) {
      const errs = err.response?.data?.errors
      setActionError((errs && Object.values(errs)[0]?.[0]) || err.response?.data?.message || 'Could not add that address.')
    } finally {
      setBusy(false)
    }
  }

  async function remove(id) {
    setActionError('')
    try {
      await api.delete(`/suppressions/${id}`)
      load()
    } catch (err) {
      setActionError(err.response?.data?.message || 'Could not remove that address.')
    }
  }

  // One address per line; commas, semicolons and spaces also separate.
  // Chunked by 500 to match the server cap; the totals accumulate.
  async function importAddresses(e) {
    e.preventDefault()
    const addresses = importText.split(/[\s,;]+/).map((s) => s.trim()).filter(Boolean)
    if (addresses.length === 0) return
    setBusy(true)
    try {
      const totals = { imported: 0, duplicates: 0, invalid: 0 }
      for (let i = 0; i < addresses.length; i += 500) {
        const { data } = await api.post('/suppressions/import', { addresses: addresses.slice(i, i + 500) })
        for (const k of Object.keys(totals)) totals[k] += data.data[k]
      }
      setImportResult(totals)
      setImportText('')
      load()
    } finally {
      setBusy(false)
    }
  }

  function exportCsv() {
    return downloadCsv('/suppressions/export.csv', `suppressions-${new Date().toISOString().slice(0, 10)}.csv`, setExporting)
  }

  if (loadError && !page) return <LoadError error={loadError} onRetry={load} />

  if (!gate.ready) {
    return !gate.showSkeleton ? null : (
      <SkeletonGroup>
        <SkeletonPageHeader action />
        <SkeletonList rows={4} />
      </SkeletonGroup>
    )
  }

  return (
    // On md+ only the list scrolls; the header and pager stay on screen.
    <ViewportPage>
      <PageHeader
        title="Suppressions"
        description="Addresses we won't send to for this account - auto-added on bounces and complaints. Other accounts' lists never affect yours."
        action={
          <div className="flex flex-wrap items-center gap-2">
            <Button variant="outline" size="sm" onClick={exportCsv} disabled={exporting || page.total === 0}>
              <Download className="h-4 w-4" /> {exporting ? 'Exporting…' : 'Export CSV'}
            </Button>
            {canWrite && (
              <Button variant="outline" size="sm" onClick={() => { setImportResult(null); setImportOpen(true) }}>
                <Upload className="h-4 w-4" /> Import
              </Button>
            )}
            {canWrite && (
              <Button onClick={() => setOpen(true)}>
                <Plus className="h-4 w-4" /> Add address
              </Button>
            )}
          </div>
        }
      />

      {actionError && !open && (
        <p className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{actionError}</p>
      )}

      {page.total === 0 ? (
        <EmptyState
          icon={ShieldBan}
          title="No suppressed addresses"
          description="Bounced and complained recipients are added here automatically to protect your reputation."
        />
      ) : (
        <>
        <TableCard>
          <ul className="divide-y divide-border">
            {page.data.map((s) => (
              <li key={s.id} className="flex items-center justify-between px-5 py-4">
                <div>
                  <div className="font-mono text-sm text-text">{s.address}</div>
                  <div className="mt-0.5 text-xs text-muted">{REASON_LABEL[s.reason] || s.reason}</div>
                </div>
                {canWrite && (
                  <button onClick={() => remove(s.id)} className="text-muted hover:text-danger">
                    <Trash2 className="h-4 w-4" />
                  </button>
                )}
              </li>
            ))}
          </ul>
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

      <Modal open={importOpen} onClose={() => setImportOpen(false)} title="Import suppressions">
        <form onSubmit={importAddresses} className="space-y-4">
          <Field label="Addresses" hint="One per line - commas and spaces also work. Every address is marked Manual.">
            <textarea
              value={importText}
              onChange={(e) => setImportText(e.target.value)}
              rows={8}
              className="w-full rounded-lg border border-border bg-bg px-3 py-2 font-mono text-sm text-text focus:border-accent focus:outline-none"
              placeholder={'user@example.com\nanother@example.com'}
              autoFocus
            />
          </Field>
          {importResult && (
            <p className="text-sm text-muted">
              Imported {importResult.imported} · {importResult.duplicates} already listed · {importResult.invalid} invalid
            </p>
          )}
          <div className="flex justify-end gap-2">
            <Button type="button" variant="ghost" onClick={() => setImportOpen(false)}>
              {importResult ? 'Done' : 'Cancel'}
            </Button>
            <Button type="submit" disabled={busy || !importText.trim()}>
              {busy ? 'Importing…' : 'Import'}
            </Button>
          </div>
        </form>
      </Modal>

      <Modal open={open} onClose={() => setOpen(false)} title="Suppress an address">
        <form onSubmit={add} className="space-y-4">
          <Field label="Email address">
            <Input
              type="email"
              value={address}
              onChange={(e) => setAddress(e.target.value)}
              placeholder="user@example.com"
              autoFocus
            />
          </Field>
          {actionError && open && <p className="text-sm text-danger">{actionError}</p>}
          <div className="flex justify-end gap-2">
            <Button type="button" variant="ghost" onClick={() => setOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" disabled={busy}>
              {busy ? 'Adding…' : 'Add'}
            </Button>
          </div>
        </form>
      </Modal>
    </ViewportPage>
  )
}
