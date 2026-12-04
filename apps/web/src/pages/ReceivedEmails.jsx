import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { Download, Inbox, Paperclip, Search } from 'lucide-react'
import api from '../lib/api'
import { useAuth } from '../auth/AuthContext'
import { dash } from '../lib/paths'
import { Button, EmptyState, Input, PageHeader, Spinner } from '../components/ui'
import SkeletonGroup, { SkeletonTable } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import LoadError from '../components/LoadError'
import useDomains from '../lib/useDomains'
import { formatDateTime } from '../lib/dates'
import StatusPill from '../components/StatusPill'
import SlideOver from '../components/SlideOver'
import CopyableMono from '../components/CopyableMono'
import FilterDropdown from '../components/FilterDropdown'
import usePerPage from '../lib/usePerPage'
import Pager from '../components/Pager'
import TableCard, { STICKY_HEAD, ViewportPage } from '../components/TableCard'

const FILTERS = ['all', 'received', 'dropped']

const DROP_REASONS = {
  address_not_accepted: 'Address not accepted by this domain',
  quota_exceeded: 'Over your daily or monthly quota',
  virus: 'Virus detected',
  account_suspended: 'Account suspended',
}

// Received (inbound) email, for every domain on the account. ?domain=acme.com
// narrows to one domain and is what each domain page links to.
export default function ReceivedEmails() {
  const { account } = useAuth()
  const [params, setParams] = useSearchParams()
  const [domain, setDomain] = useState(() => params.get('domain') || null)
  const [filter, setFilter] = useState(() => (FILTERS.includes(params.get('status')) ? params.get('status') : 'all'))
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(null)
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('receivedEmails', 50)
  const [selected, setSelected] = useState(null)
  const [loadError, setLoadError] = useState(null)
  const [attempt, setAttempt] = useState(0)
  const gate = useSkeletonGate(!!page)
  const domains = useDomains()
  const receivingDomains = domains.filter((d) => d.inbound?.enabled)

  useEffect(() => {
    const next = {}
    if (domain) next.domain = domain
    if (filter !== 'all') next.status = filter
    setParams(next, { replace: true })
  }, [domain, filter, setParams])

  useEffect(() => {
    const q = { page: pageNum, per_page: perPage }
    if (filter !== 'all') q.status = filter
    if (search) q.search = search
    if (domain) q.domain = domain
    setLoadError(null)
    // A slower, older response must not overwrite a newer one.
    let alive = true
    const t = setTimeout(
      () =>
        api
          .get('/received-emails', { params: q })
          .then((r) => alive && setPage(r.data))
          .catch((e) => alive && setLoadError(e)),
      search ? 300 : 0
    )
    return () => {
      alive = false
      clearTimeout(t)
    }
  }, [filter, search, domain, pageNum, perPage, attempt])

  const filtering = filter !== 'all' || !!search || !!domain

  return (
    <ViewportPage>
      <PageHeader
        title="Received"
        description="Email sent to your domains"
        action={
          <FilterDropdown
            label="Filter by domain"
            value={domain}
            onChange={(v) => {
              setDomain(v)
              setPageNum(1)
            }}
            options={[
              { value: null, label: 'All domains' },
              ...domains.map((d) => ({ value: d.domain, label: d.domain })),
            ]}
          />
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="flex flex-wrap gap-1.5">
          {FILTERS.map((f) => (
            <button
              key={f}
              onClick={() => {
                setFilter(f)
                setPageNum(1)
              }}
              className={`h-8 rounded-lg px-3 text-sm capitalize transition-colors ${
                filter === f ? 'bg-accent-soft font-medium text-accent' : 'text-muted hover:bg-surface'
              }`}
            >
              {f}
            </button>
          ))}
        </div>
        <div className="relative w-full sm:ml-auto sm:w-64">
          <Search className="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted" />
          <Input
            size="sm"
            value={search}
            onChange={(e) => {
              setSearch(e.target.value)
              setPageNum(1)
            }}
            placeholder="Search sender, recipient, subject..."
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
          <EmptyState icon={Inbox} title="No emails found" description="Try a different search or filter." />
        ) : (
          <EmptyState
            icon={Inbox}
            title="Nothing received yet"
            description={
              receivingDomains.length
                ? 'Mail sent to your receiving domains will appear here.'
                : 'Turn on receiving for a domain on its domain page, then add the MX record.'
            }
            action={
              !receivingDomains.length && (
                <Link to={dash(account, '/domains')}>
                  <Button variant="outline">Go to domains</Button>
                </Link>
              )
            }
          />
        )
      ) : (
        <>
          <TableCard>
            <table className="w-full text-sm">
              <thead className={STICKY_HEAD}>
                <tr className="border-b border-border text-left text-xs text-muted">
                  <th className="px-5 py-2.5 font-medium">From</th>
                  <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Subject</th>
                  <th className="hidden px-5 py-2.5 font-medium lg:table-cell">To</th>
                  <th className="px-5 py-2.5 font-medium">Status</th>
                  <th className="hidden px-5 py-2.5 font-medium md:table-cell">Received</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {page.data.map((row) => (
                  <tr key={row.id} onClick={() => setSelected(row)} className="cursor-pointer hover:bg-surface-2">
                    <td className="max-w-[12rem] truncate px-5 py-3 text-text">
                      <span className="block truncate">{row.from_name || row.from}</span>
                      {row.from_name && <span className="block truncate font-mono text-xs text-muted">{row.from}</span>}
                    </td>
                    <td className="hidden max-w-xs px-5 py-3 text-text sm:table-cell">
                      <span className="flex items-center gap-1.5">
                        <span className="truncate">{row.subject || '(no subject)'}</span>
                        {row.attachments.length > 0 && <Paperclip className="h-3.5 w-3.5 shrink-0 text-muted" />}
                      </span>
                    </td>
                    <td className="hidden max-w-[14rem] truncate px-5 py-3 font-mono text-xs text-muted lg:table-cell">
                      {row.recipients.join(', ')}
                    </td>
                    <td className="px-5 py-3">
                      <StatusPill status={row.status} />
                    </td>
                    <td className="hidden px-5 py-3 text-xs text-muted md:table-cell">
                      {formatDateTime(row.received_at)}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </TableCard>

          <Pager
            page={page}
            perPage={perPage}
            onPerPage={(v) => {
              setPerPage(v)
              setPageNum(1)
            }}
            onPage={setPageNum}
            noun={['email', 'emails']}
          />
        </>
      )}

      <SlideOver open={!!selected} onClose={() => setSelected(null)} title="Received email">
        {selected && <Detail key={selected.id} row={selected} />}
      </SlideOver>
    </ViewportPage>
  )
}

function Detail({ row }) {
  const [email, setEmail] = useState(null)
  const [view, setView] = useState('html')
  const [downloading, setDownloading] = useState(null)

  useEffect(() => {
    let alive = true
    api
      .get(`/received-emails/${row.id}`)
      .then((r) => {
        if (!alive) return
        setEmail(r.data.data)
        if (!r.data.data.html) setView('text')
      })
      .catch(() => {})
    return () => {
      alive = false
    }
  }, [row.id])

  // Files come straight from object storage: the detail carries presigned
  // R2 links (download_url / raw_download_url), opened directly - nothing is
  // proxied through our API. Only an attachment of a message kept on the S3
  // landing bucket (R2 not connected) has no link and is fetched through the
  // API as a blob (it needs the bearer + account headers).
  function open(url) {
    const a = document.createElement('a')
    a.href = url
    a.rel = 'noopener'
    a.click()
  }

  async function download(path, filename, key) {
    setDownloading(key)
    try {
      const { data } = await api.get(path, { responseType: 'blob' })
      const url = URL.createObjectURL(data)
      const a = document.createElement('a')
      a.href = url
      a.download = filename
      a.click()
      URL.revokeObjectURL(url)
    } finally {
      setDownloading(null)
    }
  }

  const e = email ?? row
  const dropped = e.status === 'dropped'

  return (
    <div className="space-y-4 text-sm">
      <Field label="Status">
        <span className="inline-flex flex-wrap items-center gap-2">
          <StatusPill status={e.status} />
          {dropped && <span className="text-xs text-muted">{DROP_REASONS[e.drop_reason] || e.drop_reason}</span>}
          {e.spam_verdict === 'FAIL' && <StatusPill status="failed" label="Spam" />}
        </span>
      </Field>
      <Field label="From">
        <span className="break-all text-text">
          {e.from_name && <span>{e.from_name} </span>}
          <span className="font-mono">{e.from_name ? `<${e.from}>` : e.from}</span>
        </span>
      </Field>
      <Field label="To">
        <span className="break-all font-mono text-text">{(e.to?.length ? e.to : e.recipients).join(', ')}</span>
      </Field>
      {e.cc?.length > 0 && (
        <Field label="Cc">
          <span className="break-all font-mono text-text">{e.cc.join(', ')}</span>
        </Field>
      )}
      {e.reply_to?.length > 0 && (
        <Field label="Reply-To">
          <span className="break-all font-mono text-text">{e.reply_to.join(', ')}</span>
        </Field>
      )}
      <Field label="Subject">
        <span className="text-text">{e.subject || '(no subject)'}</span>
      </Field>
      <Field label="Received">
        <span className="text-text">
          {formatDateTime(e.received_at)} · <span className="font-mono text-xs">{e.domain}</span>
        </span>
      </Field>
      <Field label="Checks">
        <div className="flex flex-wrap gap-1.5">
          {[
            ['SPF', e.spf_verdict],
            ['DKIM', e.dkim_verdict],
            ['DMARC', e.dmarc_verdict],
            ['Spam', e.spam_verdict],
            ['Virus', e.virus_verdict],
          ].map(([label, verdict]) => (
            <span
              key={label}
              className={`rounded-md px-1.5 py-0.5 font-mono text-[11px] ${
                verdict === 'PASS'
                  ? 'bg-success-soft text-success'
                  : verdict === 'FAIL'
                    ? 'bg-danger-soft text-danger'
                    : 'bg-surface-2 text-muted'
              }`}
            >
              {label} {verdict ? verdict.toLowerCase() : 'n/a'}
            </span>
          ))}
        </div>
      </Field>
      {e.message_id && (
        <Field label="Message-ID">
          <CopyableMono value={e.message_id} truncate />
        </Field>
      )}

      {e.attachments?.length > 0 && (
        <Field label="Attachments">
          <ul className="space-y-1.5">
            {e.attachments.map((a) => (
              <li key={a.index} className="flex items-center justify-between gap-2">
                <span className="flex min-w-0 items-center gap-1.5 text-text">
                  <Paperclip className="h-3.5 w-3.5 shrink-0 text-muted" />
                  <span className="truncate">{a.filename || `attachment-${a.index}`}</span>
                  <span className="shrink-0 text-xs text-muted">{formatBytes(a.size)}</span>
                </span>
                {!dropped && email && (
                  <Button
                    size="sm"
                    variant="ghost"
                    aria-label={`Download ${a.filename || 'attachment'}`}
                    disabled={downloading === a.index}
                    onClick={() =>
                      a.download_url
                        ? open(a.download_url)
                        : download(`/received-emails/${row.id}/attachments/${a.index}`, a.filename || `attachment-${a.index}`, a.index)
                    }
                  >
                    <Download className="h-4 w-4" />
                  </Button>
                )}
              </li>
            ))}
          </ul>
        </Field>
      )}

      {dropped ? (
        <p className="rounded-lg bg-surface-2 px-3 py-2.5 text-sm text-muted">
          This message was dropped, so its content was not kept.
        </p>
      ) : !email ? (
        <Spinner className="h-4 w-4" />
      ) : (
        <div>
          <div className="mb-2 flex items-center justify-between gap-2">
            <div className="flex gap-1">
              {['html', 'text'].map((v) => (
                <button
                  key={v}
                  type="button"
                  disabled={v === 'html' ? !email.html : !email.text}
                  onClick={() => setView(v)}
                  className={`h-7 rounded-md px-2.5 text-xs uppercase transition-colors disabled:opacity-40 ${
                    view === v ? 'bg-accent-soft font-medium text-accent' : 'text-muted hover:bg-surface-2'
                  }`}
                >
                  {v}
                </button>
              ))}
            </div>
            {email.raw_download_url && (
              <Button size="sm" variant="outline" onClick={() => open(email.raw_download_url)}>
                <Download className="h-4 w-4" /> .eml
              </Button>
            )}
          </div>
          {view === 'html' && email.html ? (
            // sandbox="" = no scripts, no forms, no same-origin: the sender's
            // HTML can render but never act. Light background on purpose -
            // mail is designed for white.
            <iframe
              title="Email body"
              sandbox=""
              srcDoc={email.html}
              className="h-[420px] w-full rounded-lg border border-border bg-white"
            />
          ) : (
            <pre className="max-h-[420px] overflow-auto whitespace-pre-wrap break-words rounded-lg border border-border bg-surface-2 p-3 font-mono text-xs text-text">
              {email.text || '(no text body)'}
            </pre>
          )}
          {email.truncated && (
            <p className="mt-2 text-xs text-muted">The body was very large and is shown shortened. The .eml has it all.</p>
          )}
        </div>
      )}
    </div>
  )
}

function Field({ label, children }) {
  return (
    <div>
      <div className="mb-1 text-xs text-muted">{label}</div>
      {children}
    </div>
  )
}

function formatBytes(n) {
  if (n < 1024) return `${n} B`
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`
  return `${(n / 1024 / 1024).toFixed(1)} MB`
}
