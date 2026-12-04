import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { Globe } from 'lucide-react'
import api from '../../lib/api'
import { Button, EmptyState, Field, Input, Modal, PageHeader, Select } from '../../components/ui'
import { SUSPENSION_CATEGORIES } from '../../lib/suspensionCategories'
import SkeletonGroup, { SkeletonTable } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import { formatDate } from '../../lib/dates'
import StatusPill from '../../components/StatusPill'
import usePerPage from '../../lib/usePerPage'
import Pager from '../../components/Pager'
import TableCard, { STICKY_HEAD, ViewportPage } from '../../components/TableCard'
import ThrowawayProviders, { AllowModal } from '../../components/superadmin/ThrowawayProviders'

// Two independent domain blocklists sharing one page component:
//  - kind="email"   (Users > Email domains): refuses SIGNUP addresses;
//  - kind="sending" (Deliverability > Blocked domains): refuses SENDING domains.
// One entry blocks the domain and every subdomain under it. Accounts that were
// already in are not touched by a block - the Accounts column is how the
// operator finds and suspends them.
const COPY = {
  email: {
    title: 'Email domains',
    description: 'Signup email domains (and their subdomains) that may not create an account',
    action: 'Ban an email domain',
    emptyTitle: 'No banned email domains',
    emptyBody: 'Ban a domain to refuse new signups from addresses at it.',
    modalTitle: 'Ban an email domain',
    hint: 'Refuses new signups from any address at this domain or its subdomains (e.g. ali@example.com). Existing accounts are not changed - you can suspend them next.',
    submit: 'Ban domain',
    submitting: 'Banning...',
    lift: 'Lift ban',
    liftTitle: (d) => `Lift the ban on ${d}?`,
    liftBody: 'New signups from addresses at this domain will be accepted again. Suspended accounts stay suspended.',
    matchesBody: 'Signed up with an address under this domain.',
  },
  sending: {
    title: 'Blocked domains',
    description: 'Domains (and their subdomains) that may not be added or verified as sending domains',
    action: 'Block a domain',
    emptyTitle: 'No blocked domains',
    emptyBody: 'Block a domain to stop it being used as a sending domain.',
    modalTitle: 'Block a sending domain',
    hint: 'Every subdomain is blocked too. Signups are not affected - use Users > Email domains for that. Existing accounts are not changed - you can suspend them next.',
    submit: 'Block domain',
    submitting: 'Blocking...',
    lift: 'Unblock',
    liftTitle: (d) => `Unblock ${d}?`,
    liftBody: 'It can be added and verified as a sending domain again. Suspended accounts stay suspended.',
    matchesBody: 'Holding a sending domain under this domain.',
  },
}

export default function SuperadminBlockedDomains({ kind = 'sending' }) {
  const copy = COPY[kind]
  const [page, setPage] = useState(null)
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage(kind === 'email' ? 'saEmailDomains' : 'saBlockedDomains', 25)
  const [search, setSearch] = useState('')
  const [adding, setAdding] = useState(false)
  const [lifting, setLifting] = useState(null)
  const [viewing, setViewing] = useState(null)
  // kind="email" only: the table also lists every throwaway provider.
  const [source, setSource] = useState('all')
  const [allowing, setAllowing] = useState(null)
  const [statusKey, setStatusKey] = useState(0)
  const gate = useSkeletonGate(!!page)

  const load = useCallback(() => {
    const params = { kind, page: pageNum, per_page: perPage }
    if (search.trim()) params.search = search.trim()
    if (kind === 'email' && source !== 'all') params.source = source
    return api.get('/superadmin/blocked-domains', { params }).then((r) => setPage(r.data))
  }, [kind, pageNum, perPage, search, source])

  async function removeAllow(domain) {
    await api.delete(`/superadmin/disposable-domains/allow/${encodeURIComponent(domain)}`)
    setStatusKey((k) => k + 1)
    load()
  }

  useEffect(() => {
    const t = setTimeout(load, search ? 300 : 0)
    return () => clearTimeout(t)
  }, [load, search])

  return (
    <ViewportPage>
      <PageHeader
        title={copy.title}
        description={copy.description}
        action={<Button onClick={() => setAdding(true)}>{copy.action}</Button>}
      />

      {kind === 'email' && <ThrowawayProviders onChanged={load} reloadKey={statusKey} />}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Input
          value={search}
          onChange={(e) => {
            setSearch(e.target.value)
            setPageNum(1)
          }}
          placeholder="Search domains..."
          className="max-w-sm"
        />
        {kind === 'email' && (
          <SourceFilter
            value={source}
            counts={page?.counts}
            onChange={(v) => {
              setSource(v)
              setPageNum(1)
            }}
          />
        )}
      </div>

      {!gate.ready ? (
        gate.showSkeleton && (
          <SkeletonGroup>
            <SkeletonTable cols={4} rows={6} />
          </SkeletonGroup>
        )
      ) : page.data.length === 0 ? (
        <EmptyState
          icon={Globe}
          title={search ? 'No match' : source === 'throwaway' ? 'No throwaway providers' : copy.emptyTitle}
          description={search ? 'That domain is not on the list.' : source === 'throwaway' ? 'The throwaway list is empty.' : copy.emptyBody}
        />
      ) : (
        <>
          <TableCard>
            <table className="w-full text-sm">
              <thead className={STICKY_HEAD}>
                <tr className="border-b border-border text-left text-xs text-muted">
                  <th className="px-5 py-2.5 font-medium">Domain</th>
                  <th className="px-5 py-2.5 font-medium">Accounts</th>
                  <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Reason</th>
                  <th className="hidden px-5 py-2.5 font-medium md:table-cell">Added</th>
                  <th className="px-5 py-2.5" />
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {page.data.map((b) =>
                  b.type === 'throwaway' ? (
                    <ThrowawayRow
                      key={b.id}
                      row={b}
                      onAllow={() => setAllowing(b.domain)}
                      onRemoveAllow={() => removeAllow(b.domain)}
                    />
                  ) : (
                  <tr key={b.id}>
                    <td className="px-5 py-3">
                      <div className="font-mono text-xs text-text">{b.domain}</div>
                      <div className="text-xs text-muted">+ all subdomains</div>
                    </td>
                    <td className="px-5 py-3">
                      {b.matching_users > 0 ? (
                        <button
                          type="button"
                          onClick={() => setViewing(b)}
                          className="text-sm font-medium text-primary hover:underline"
                        >
                          {b.matching_users} existing
                        </button>
                      ) : (
                        <span className="text-xs text-muted">None</span>
                      )}
                    </td>
                    <td className="hidden max-w-xs truncate px-5 py-3 text-muted sm:table-cell">{b.reason || '-'}</td>
                    <td className="hidden px-5 py-3 text-xs text-muted md:table-cell">
                      {formatDate(b.created_at)}
                      {b.blocked_by && ` · ${b.blocked_by.name}`}
                    </td>
                    <td className="px-5 py-3 text-right">
                      <Button size="sm" variant="ghost" onClick={() => setLifting(b)}>
                        {copy.lift}
                      </Button>
                    </td>
                  </tr>
                  ),
                )}
              </tbody>
            </table>
          </TableCard>

          <Pager
            page={page}
            perPage={perPage}
            onPerPage={(v) => { setPerPage(v); setPageNum(1) }}
            onPage={setPageNum}
            noun={['domain', 'domains']}
          />
        </>
      )}

      <BlockModal
        kind={kind}
        copy={copy}
        open={adding}
        onClose={() => setAdding(false)}
        onBlocked={(row) => {
          setAdding(false)
          load()
          if (row.matching_users > 0) setViewing(row)
        }}
      />
      <UnblockModal
        copy={copy}
        entry={lifting}
        onClose={() => setLifting(null)}
        onLifted={() => {
          setLifting(null)
          load()
        }}
      />
      <MatchesModal copy={copy} entry={viewing} onClose={() => setViewing(null)} onChanged={load} />
      {kind === 'email' && (
        <AllowModal
          domain={allowing}
          onClose={() => setAllowing(null)}
          onAllowed={() => {
            setAllowing(null)
            setStatusKey((k) => k + 1)
            load()
          }}
        />
      )}
    </ViewportPage>
  )
}

const SOURCES = [
  { value: 'all', label: 'All' },
  { value: 'ban', label: 'Your bans', count: 'ban' },
  { value: 'throwaway', label: 'Throwaway providers', count: 'throwaway' },
]

function SourceFilter({ value, counts, onChange }) {
  return (
    <div className="flex flex-wrap gap-1 rounded-lg border border-border p-1">
      {SOURCES.map((s) => (
        <button
          key={s.value}
          type="button"
          onClick={() => onChange(s.value)}
          className={`rounded-md px-3 py-1 text-xs font-medium ${
            value === s.value ? 'bg-accent-soft text-accent' : 'text-muted hover:text-text'
          }`}
        >
          {s.label}
          {s.count && counts && <span className="ml-1.5 opacity-70">{counts[s.count].toLocaleString()}</span>}
        </button>
      ))}
    </div>
  )
}

// A provider from the automatic throwaway lists. It is refused at signup
// unless the operator allowed it; "Allow" is the way to un-refuse it (a ban
// row's "Lift ban" has no meaning here - the list is not ours to edit).
function ThrowawayRow({ row, onAllow, onRemoveAllow }) {
  const [busy, setBusy] = useState(false)
  const list = row.source === 'own' ? 'our list' : 'community list'

  return (
    <tr>
      <td className="px-5 py-3">
        <div className="font-mono text-xs text-text">{row.domain}</div>
        <div className="text-xs text-muted">+ all subdomains</div>
      </td>
      <td className="px-5 py-3">
        {row.matching_users > 0 ? (
          <span className="text-sm font-medium text-text">{row.matching_users} existing</span>
        ) : (
          <span className="text-xs text-muted">None</span>
        )}
      </td>
      <td className="hidden max-w-xs truncate px-5 py-3 sm:table-cell">
        {row.allowed ? (
          <span className="text-success">Allowed{row.allowed_reason ? ` · ${row.allowed_reason}` : ''}</span>
        ) : (
          <span className="text-muted">Throwaway provider · {list}</span>
        )}
      </td>
      <td className="hidden px-5 py-3 text-xs text-muted md:table-cell">Automatic</td>
      <td className="px-5 py-3 text-right">
        {row.allowed ? (
          <Button
            size="sm"
            variant="ghost"
            disabled={busy}
            onClick={async () => {
              setBusy(true)
              try {
                await onRemoveAllow()
              } finally {
                setBusy(false)
              }
            }}
          >
            {busy ? 'Working...' : 'Block again'}
          </Button>
        ) : (
          <Button size="sm" variant="ghost" onClick={onAllow}>
            Allow
          </Button>
        )}
      </td>
    </tr>
  )
}

function BlockModal({ kind, copy, open, onClose, onBlocked }) {
  const [domain, setDomain] = useState('')
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  function close() {
    setDomain('')
    setReason('')
    setError('')
    onClose()
  }

  async function submit(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      const r = await api.post('/superadmin/blocked-domains', { kind, domain: domain.trim(), reason: reason || null })
      setDomain('')
      setReason('')
      onBlocked(r.data.data)
    } catch (err) {
      setError(err.response?.data?.message || 'Could not block the domain.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={open} onClose={close} title={copy.modalTitle}>
      {error && <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      <form onSubmit={submit} className="space-y-4">
        <Field label="Domain" hint={copy.hint}>
          <Input value={domain} onChange={(e) => setDomain(e.target.value)} placeholder="example.com" required />
        </Field>
        <Field label="Reason">
          <Input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} />
        </Field>
        <div className="flex justify-end gap-2">
          <Button type="button" variant="ghost" onClick={close}>
            Cancel
          </Button>
          <Button type="submit" variant="danger" disabled={busy || !domain.trim()}>
            {busy ? copy.submitting : copy.submit}
          </Button>
        </div>
      </form>
    </Modal>
  )
}

function UnblockModal({ copy, entry, onClose, onLifted }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  async function lift() {
    setError('')
    setBusy(true)
    try {
      await api.delete(`/superadmin/blocked-domains/${entry.id}`)
      onLifted()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not unblock the domain.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={!!entry} onClose={onClose} title={copy.liftTitle(entry?.domain)}>
      {error && <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      <p className="mb-4 text-sm text-muted">
        {copy.liftBody}
      </p>
      <div className="flex justify-end gap-2">
        <Button variant="ghost" onClick={onClose}>
          Cancel
        </Button>
        <Button disabled={busy} onClick={lift}>
          {busy ? 'Working...' : copy.lift}
        </Button>
      </div>
    </Modal>
  )
}

function MatchesModal({ copy, entry, onClose, onChanged }) {
  const [rows, setRows] = useState(null)
  const [reason, setReason] = useState('')
  const [category, setCategory] = useState('spam')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [done, setDone] = useState(null)

  const load = useCallback(() => {
    if (!entry) return
    api.get(`/superadmin/blocked-domains/${entry.id}/matches`).then((r) => setRows(r.data))
  }, [entry])

  useEffect(() => {
    setRows(null)
    setDone(null)
    setError('')
    setReason(entry ? `${entry.kind === 'email' ? 'Banned email domain' : 'Blocked domain'}: ${entry.domain}` : '')
    load()
  }, [entry, load])

  const suspendable = rows ? rows.data.filter((u) => !u.suspended_at && !u.is_superadmin).length : 0

  async function suspendAll() {
    setError('')
    setBusy(true)
    try {
      const r = await api.post(`/superadmin/blocked-domains/${entry.id}/suspend-matches`, { reason, category })
      setDone(r.data.data.suspended)
      load()
      onChanged()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not suspend the accounts.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={!!entry} onClose={onClose} title={`Accounts under ${entry?.domain}`} size="xl">
      {error && <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      {done !== null && (
        <div className="mb-3 rounded-lg bg-success-soft px-3 py-2 text-sm text-success">
          Suspended {done} account{done === 1 ? '' : 's'}.
        </div>
      )}

      {!rows ? (
        <p className="py-6 text-center text-sm text-muted">Loading...</p>
      ) : rows.data.length === 0 ? (
        <p className="py-6 text-center text-sm text-muted">No existing accounts match.</p>
      ) : (
        <>
          <p className="mb-3 text-sm text-muted">
            {copy.matchesBody}
            {rows.total > rows.data.length && ` Showing ${rows.data.length} of ${rows.total}.`}
          </p>
          <div className="mb-4 max-h-80 overflow-y-auto rounded-lg border border-border">
            <ul className="divide-y divide-border">
              {rows.data.map((u) => (
                <li key={u.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5">
                  <div className="min-w-0">
                    <Link to={`/superadmin/users/${u.id}`} className="text-sm font-medium text-text hover:underline">
                      {u.name}
                    </Link>
                    <div className="truncate text-xs text-muted">{u.email}</div>
                    {u.domains.length > 0 && (
                      <div className="truncate font-mono text-xs text-muted">{u.domains.join(', ')}</div>
                    )}
                  </div>
                  <StatusPill status={u.suspended_at ? 'suspended' : 'active'} />
                </li>
              ))}
            </ul>
          </div>

          <div className="space-y-3 border-t border-border pt-4">
            <Field label="Category">
              <Select value={category} onChange={(e) => setCategory(e.target.value)}>
                {SUSPENSION_CATEGORIES.map((c) => (
                  <option key={c.value} value={c.value}>
                    {c.label}
                  </option>
                ))}
              </Select>
            </Field>
            <Field label="Suspension reason" hint="Superadmins and your own account are always skipped.">
              <Input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} />
            </Field>
            <div className="flex justify-end gap-2">
              <Button variant="ghost" onClick={onClose}>
                Close
              </Button>
              <Button variant="danger" disabled={busy || !reason.trim() || suspendable === 0} onClick={suspendAll}>
                {busy
                  ? 'Suspending...'
                  : rows.total > rows.data.length
                    ? 'Suspend all matching'
                    : `Suspend ${suspendable} account${suspendable === 1 ? '' : 's'}`}
              </Button>
            </div>
          </div>
        </>
      )}
    </Modal>
  )
}
