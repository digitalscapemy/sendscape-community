import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { Download, Mail, Search } from 'lucide-react'
import api from '../lib/api'
import { Button, EmptyState, Input, PageHeader } from '../components/ui'
import SkeletonGroup, { SkeletonTable } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import LoadError from '../components/LoadError'
import useDomains from '../lib/useDomains'
import { formatDateTime } from '../lib/dates'
import StatusPill from '../components/StatusPill'
import { sendReason } from '../lib/sendStatus'
import SlideOver from '../components/SlideOver'
import CopyableMono from '../components/CopyableMono'
import FilterDropdown from '../components/FilterDropdown'
import SendTimeline from '../components/SendTimeline'
import DeliverabilityInsights from '../components/DeliverabilityInsights'
import DateRangePicker from '../components/DateRangePicker'
import { filtersFromParams, filtersToParams } from '../lib/emailFilters'
import usePerPage from '../lib/usePerPage'
import Pager from '../components/Pager'
import TableCard, { STICKY_HEAD, ViewportPage } from '../components/TableCard'
import { channelLabel } from '../lib/channels'

const FILTERS = ['all', 'accepted', 'delivered', 'bounced', 'complained', 'failed']

// Email Logs: the list opens straight onto the screen. The status tiles and
// chart live on the Overview, whose tiles deep-link here as ?status=...
export default function SendLog() {
  const [params, setParams] = useSearchParams()
  const [initial] = useState(() => filtersFromParams(params))
  const [page, setPage] = useState(null)
  const [filter, setFilter] = useState(initial.status)
  const [search, setSearch] = useState('')
  const [domainId, setDomainId] = useState(initial.domainId)
  const [range, setRange] = useState(initial.range)
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('sendLogs', 50)
  const [selected, setSelected] = useState(null)
  const [detail, setDetail] = useState(null) // the row + its SES timeline
  const [exporting, setExporting] = useState(false)
  const [loadError, setLoadError] = useState(null)
  // Bumped by Retry to re-run the list effect with the same filters.
  const [attempt, setAttempt] = useState(0)
  const gate = useSkeletonGate(!!page)
  const domains = useDomains()

  // Mirror the filters into the URL so a reload or a shared link keeps them.
  useEffect(() => {
    setParams(filtersToParams({ status: filter, domainId, range }), { replace: true })
  }, [filter, domainId, range, setParams])

  useEffect(() => {
    const params = { page: pageNum, per_page: perPage }
    if (filter !== 'all') params.status = filter
    if (search) params.search = search
    if (domainId) params.domain_id = domainId
    if (range.from) params.from = range.from
    if (range.to) params.to = range.to
    setLoadError(null)
    // A slower, older response (typing "ali" then "alice") must not land last.
    let alive = true
    const t = setTimeout(
      () =>
        api
          .get('/send-logs', { params })
          .then((r) => alive && setPage(r.data))
          .catch((e) => alive && setLoadError(e)),
      search ? 300 : 0,
    )
    return () => {
      alive = false
      clearTimeout(t)
    }
  }, [filter, search, domainId, range, pageNum, perPage, attempt])

  useEffect(() => {
    if (!selected) return undefined
    let alive = true
    setDetail(null)
    api.get(`/send-logs/${selected.id}`).then((r) => alive && setDetail(r.data.data)).catch(() => {})
    return () => {
      alive = false
    }
  }, [selected])

  const filtering = filter !== 'all' || !!search || !!domainId || !!range.from

  // Same filters as the list. The API needs the bearer + account headers, so
  // fetch as a blob and trigger the download client-side (a plain <a href>
  // would arrive unauthenticated) - the pattern Credits uses for invoices.
  async function exportCsv() {
    setExporting(true)
    try {
      const params = {}
      if (filter !== 'all') params.status = filter
      if (search) params.search = search
      if (domainId) params.domain_id = domainId
      if (range.from) params.from = range.from
      if (range.to) params.to = range.to
      const { data } = await api.get('/send-logs/export.csv', { params, responseType: 'blob' })
      const url = URL.createObjectURL(data)
      const a = document.createElement('a')
      a.href = url
      a.download = `send-logs-${new Date().toISOString().slice(0, 10)}.csv`
      a.click()
      URL.revokeObjectURL(url)
    } finally {
      setExporting(false)
    }
  }

  return (
    // On md+ the page fills <main> and only the table body scrolls, so the
    // header, filters and pagination stay on screen. Phones scroll the page.
    <ViewportPage>
      <PageHeader
        title="Email Logs"
        action={
          <div className="flex flex-wrap items-center gap-2">
            <FilterDropdown
              label="Filter by domain"
              value={domainId}
              onChange={(v) => { setDomainId(v); setPageNum(1) }}
              options={[
                { value: null, label: 'All domains' },
                ...domains.map((d) => ({ value: d.id, label: d.domain })),
              ]}
            />
            <DateRangePicker value={range} onChange={(v) => { setRange(v); setPageNum(1) }} />
            <Button variant="outline" size="sm" onClick={exportCsv} disabled={exporting || !page || page.total === 0}>
              <Download className="h-4 w-4" /> {exporting ? 'Exporting…' : 'Export CSV'}
            </Button>
          </div>
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="flex flex-wrap gap-1.5">
          {FILTERS.map((f) => (
            <button
              key={f}
              onClick={() => { setFilter(f); setPageNum(1) }}
              className={`h-8 rounded-lg px-3 text-sm capitalize transition-colors ${
                filter === f ? 'bg-accent-soft text-accent font-medium' : 'text-muted hover:bg-surface'
              }`}
            >
              {f}
            </button>
          ))}
        </div>
        <Link
          to="/docs/send-statuses"
          target="_blank"
          rel="noopener"
          className="text-sm whitespace-nowrap text-accent hover:underline"
        >
          What do these statuses mean?
        </Link>
        <div className="relative w-full sm:ml-auto sm:w-64">
          <Search className="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted" />
          <Input
            size="sm"
            value={search}
            onChange={(e) => { setSearch(e.target.value); setPageNum(1) }}
            placeholder="Search recipient..."
            className="pl-8"
          />
        </div>
      </div>

      {loadError && !page ? (
        <LoadError error={loadError} onRetry={() => setAttempt((n) => n + 1)} />
      ) : !gate.ready ? (
        gate.showSkeleton && (
          <SkeletonGroup>
            <SkeletonTable cols={4} rows={8} />
          </SkeletonGroup>
        )
      ) : page.data.length === 0 ? (
        filtering ? (
          <EmptyState icon={Mail} title="No emails found" description="Try a different search or filter." />
        ) : (
          <EmptyState icon={Mail} title="No emails yet" description="Sent messages will appear here." />
        )
      ) : (
        <>
        <TableCard>
          <table className="w-full text-sm">
            <thead className={STICKY_HEAD}>
              <tr className="border-b border-border text-left text-xs text-muted">
                <th className="px-5 py-2.5 font-medium">Recipient</th>
                <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Subject</th>
                <th className="px-5 py-2.5 font-medium">Status</th>
                <th className="hidden px-5 py-2.5 font-medium md:table-cell">Reason</th>
                <th className="hidden px-5 py-2.5 font-medium lg:table-cell">Source</th>
                <th className="hidden px-5 py-2.5 font-medium md:table-cell">Sent</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-border">
              {page.data.map((row) => (
                <tr
                  key={row.id}
                  onClick={() => setSelected(row)}
                  className="cursor-pointer hover:bg-surface-2"
                >
                  <td className="px-5 py-3 font-mono text-xs text-text">{row.to_address}</td>
                  <td className="hidden max-w-xs truncate px-5 py-3 text-text sm:table-cell">
                    {row.subject || '-'}
                  </td>
                  <td className="px-5 py-3">
                    <StatusPill status={row.status} />
                  </td>
                  <td className="hidden max-w-[16rem] truncate px-5 py-3 text-xs text-muted md:table-cell" title={sendReason(row)}>
                    {sendReason(row) || '-'}
                  </td>
                  <td className="hidden px-5 py-3 text-xs text-muted lg:table-cell">{channelLabel(row.channel)}</td>
                  <td className="hidden px-5 py-3 text-xs text-muted md:table-cell">
                    {formatDateTime(row.created_at)}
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
          noun={['email', 'emails']}
        />
        </>
      )}

      <SlideOver open={!!selected} onClose={() => setSelected(null)} title="Email details">
        {selected && (
          <div className="space-y-4 text-sm">
            <Row label="Status">
              <span className="inline-flex flex-wrap items-center gap-2">
                <StatusPill status={selected.status} />
                {(selected.status === 'accepted' || selected.status === 'delayed') && (
                  <span className="text-xs text-muted">{sendReason(selected)}</span>
                )}
                {selected.bounce_type === 'Transient' && (
                  <span className="text-xs text-muted">soft bounce · address not suppressed</span>
                )}
                {selected.bounce_sub_type && (
                  <span className="text-xs text-muted">{selected.bounce_sub_type}</span>
                )}
              </span>
            </Row>
            <Row label="To">
              <span className="font-mono text-text">{selected.recipients?.to?.join(', ') || selected.to_address}</span>
            </Row>
            {selected.recipients?.cc?.length > 0 && (
              <Row label="Cc">
                <span className="font-mono text-text">{selected.recipients.cc.join(', ')}</span>
              </Row>
            )}
            {selected.recipients?.bcc?.length > 0 && (
              <Row label="Bcc">
                <span className="font-mono text-text">{selected.recipients.bcc.join(', ')}</span>
              </Row>
            )}
            {selected.tags && Object.keys(selected.tags).length > 0 && (
              <Row label="Tags">
                <div className="flex flex-wrap gap-1">
                  {(Array.isArray(selected.tags) ? selected.tags : Object.entries(selected.tags).map(([name, value]) => ({ name, value }))).map((t) => (
                    <span key={t.name} className="rounded-md bg-surface-2 px-1.5 py-0.5 font-mono text-[11px] text-muted">
                      {t.name}={t.value}
                    </span>
                  ))}
                </div>
              </Row>
            )}
            <Row label="From">
              <span className="font-mono text-text">{selected.from_address}</span>
            </Row>
            <Row label="Subject">
              <span className="text-text">{selected.subject || '-'}</span>
            </Row>
            <Row label="Channel">
              <span className="text-text">{channelLabel(selected.channel)}</span>
            </Row>
            {selected.ses_message_id && (
              <Row label="Message ID">
                <CopyableMono value={selected.ses_message_id} truncate />
              </Row>
            )}
            {selected.error && (
              <Row label="Error">
                <span className="text-danger">{selected.error}</span>
              </Row>
            )}
            <Row label="Sent at">
              <span className="text-text">{formatDateTime(selected.created_at)}</span>
            </Row>
            <SendTimeline log={detail ?? selected} events={detail?.events} />
            {selected.status !== 'rejected' && <DeliverabilityInsights logId={selected.id} />}
          </div>
        )}
      </SlideOver>
    </ViewportPage>
  )
}

function Row({ label, children }) {
  return (
    <div>
      <div className="mb-1 text-xs text-muted">{label}</div>
      {children}
    </div>
  )
}
