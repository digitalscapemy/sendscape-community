import { useEffect, useRef, useState } from 'react'
import { AlertCircle, Filter, Pencil, Plus, Tags, Trash2, Upload, Users, X } from 'lucide-react'
import Papa from 'papaparse'
import api from '../lib/api'
import { useAuth } from '../auth/AuthContext'
import { Button, Card, EmptyState, Field, Input, Modal, PageHeader, Select, Spinner } from '../components/ui'
import SkeletonGroup, { SkeletonTable } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import LoadError from '../components/LoadError'
import { formatDate } from '../lib/dates'
import StatusPill from '../components/StatusPill'
import SlideOver from '../components/SlideOver'
import FilterDropdown from '../components/FilterDropdown'
import Toggle from '../components/Toggle'
import QuotaBar from '../components/QuotaBar'
import GroupPills from '../components/GroupPills'
import usePerPage from '../lib/usePerPage'
import Pager from '../components/Pager'
import TableCard, { STICKY_HEAD, ViewportPage } from '../components/TableCard'

const FILTERS = ['all', 'subscribed', 'unsubscribed']
const PILL = {
  subscribed: { status: 'enabled', label: 'Subscribed' },
  unsubscribed: { status: 'disabled', label: 'Unsubscribed' },
}
const IMPORT_CHUNK = 500
// Mirrors App\Rules\PropertyMap: keys [a-z0-9_]{1,40}, <= 20 of them, and the
// built-in merge fields can never be property names.
const MAX_PROPERTIES = 20
const RESERVED_KEYS = ['first_name', 'last_name', 'email', 'unsubscribe_url']

function toPropertyKey(raw) {
  return String(raw || '')
    .trim()
    .toLowerCase()
    .replace(/[\s-]+/g, '_')
    .replace(/[^a-z0-9_]/g, '')
    .slice(0, 40)
}

// [{key, value}] rows -> the map the API stores (blank keys skipped).
function rowsToProperties(rows) {
  const out = {}
  for (const row of rows) {
    const key = toPropertyKey(row.key)
    if (key && !RESERVED_KEYS.includes(key) && row.value.trim() !== '') out[key] = row.value.trim()
  }
  return out
}

function propertiesToRows(map) {
  return Object.entries(map || {}).map(([key, value]) => ({ key, value: String(value ?? '') }))
}

export default function Contacts() {
  const { user } = useAuth()
  const [page, setPage] = useState(null)
  const [groups, setGroups] = useState([])
  const [filter, setFilter] = useState('all')
  const [groupId, setGroupId] = useState(null)
  const [search, setSearch] = useState('')
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('contacts', 25)
  const [totalContacts, setTotalContacts] = useState(null)
  const [selected, setSelected] = useState(null)
  const [addOpen, setAddOpen] = useState(false)
  const [importOpen, setImportOpen] = useState(false)
  const [groupsOpen, setGroupsOpen] = useState(false)
  const [segments, setSegments] = useState([])
  const [segmentsOpen, setSegmentsOpen] = useState(false)
  const [propertyKeys, setPropertyKeys] = useState([])
  const [loadError, setLoadError] = useState(null)
  // Bumped by Retry to re-run the list effect with the same filters.
  const [attempt, setAttempt] = useState(0)
  const gate = useSkeletonGate(!!page)

  const filtering = filter !== 'all' || !!search || !!groupId

  function loadGroups() {
    api.get('/contact-groups').then((r) => setGroups(r.data.data))
  }
  function loadSegments() {
    api.get('/segments').then((r) => setSegments(r.data.data))
  }
  function loadPropertyKeys() {
    api.get('/contacts/property-keys').then((r) => setPropertyKeys(r.data.data))
  }
  useEffect(() => {
    loadGroups()
    loadSegments()
    loadPropertyKeys()
  }, [])

  useEffect(() => {
    const params = { page: pageNum, per_page: perPage }
    if (filter !== 'all') params.status = filter
    if (search) params.search = search
    if (groupId) params.group_id = groupId
    setLoadError(null)
    // A slower, older response must not overwrite a newer one.
    let alive = true
    const t = setTimeout(
      () =>
        api
          .get('/contacts', { params })
          .then((r) => {
            if (!alive) return
            setPage(r.data)
            // The unfiltered total doubles as the cap-usage counter.
            if (!(filter !== 'all' || search || groupId)) setTotalContacts(r.data.total)
          })
          .catch((e) => alive && setLoadError(e)),
      search ? 300 : 0,
    )
    return () => {
      alive = false
      clearTimeout(t)
    }
  }, [filter, search, groupId, pageNum, perPage, attempt])

  function reload() {
    // Silent refetch (no skeleton re-arm) of the current view + the cap counter.
    const params = { page: pageNum, per_page: perPage }
    if (filter !== 'all') params.status = filter
    if (search) params.search = search
    if (groupId) params.group_id = groupId
    api.get('/contacts', { params }).then((r) => {
      setPage(r.data)
      if (!filtering) setTotalContacts(r.data.total)
    })
    if (filtering) api.get('/contacts').then((r) => setTotalContacts(r.data.total))
    // Segment counts and the property-key list both follow the data.
    loadSegments()
    loadPropertyKeys()
  }

  const limit = user?.contact_limit ?? null

  return (
    // On md+ only the table scrolls; the header, filters and pager stay on screen.
    <ViewportPage>
      <PageHeader
        title="Contacts"
        action={
          <div className="flex flex-wrap items-center gap-2">
            <Button variant="outline" onClick={() => setGroupsOpen(true)}>
              <Tags className="h-4 w-4" /> Manage groups
            </Button>
            <Button variant="outline" onClick={() => setSegmentsOpen(true)}>
              <Filter className="h-4 w-4" /> Segments
            </Button>
            <Button variant="outline" onClick={() => setImportOpen(true)}>
              <Upload className="h-4 w-4" /> Import CSV
            </Button>
            <Button onClick={() => setAddOpen(true)}>
              <Plus className="h-4 w-4" /> Add contact
            </Button>
          </div>
        }
      />

      {limit !== null && totalContacts !== null && totalContacts >= limit * 0.8 && (
        <Card className="mb-4 px-5 py-4">
          <QuotaBar used={totalContacts} limit={limit} label="Contacts stored" />
          {totalContacts >= limit && (
            <p className="mt-2 text-xs text-muted">
              You&apos;ve reached your contact limit. Upgrade your marketing plan to add more.
            </p>
          )}
        </Card>
      )}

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
        <FilterDropdown
          label="Filter by group"
          value={groupId}
          onChange={(v) => { setGroupId(v); setPageNum(1) }}
          options={[
            { value: null, label: 'All groups' },
            ...groups.map((g) => ({ value: g.id, label: g.name })),
          ]}
        />
        <div className="relative w-full sm:ml-auto sm:w-64">
          <Input
            size="sm"
            value={search}
            onChange={(e) => { setSearch(e.target.value); setPageNum(1) }}
            placeholder="Search email or name..."
          />
        </div>
      </div>

      {loadError && !page ? (
        <LoadError error={loadError} onRetry={() => setAttempt((n) => n + 1)} />
      ) : !gate.ready ? (
        gate.showSkeleton && (
          <SkeletonGroup>
            <SkeletonTable cols={5} rows={8} />
          </SkeletonGroup>
        )
      ) : page.data.length === 0 ? (
        filtering ? (
          <EmptyState icon={Users} title="No contacts found" description="Try a different search or filter." />
        ) : (
          <EmptyState
            icon={Users}
            title="No contacts yet"
            description="Add contacts one by one or import a CSV to build your audience."
            action={
              <Button onClick={() => setAddOpen(true)}>
                <Plus className="h-4 w-4" /> Add contact
              </Button>
            }
          />
        )
      ) : (
        <>
          <TableCard>
            <table className="w-full text-sm">
              <thead className={STICKY_HEAD}>
                <tr className="border-b border-border text-left text-xs text-muted">
                  <th className="px-5 py-2.5 font-medium">Email</th>
                  <th className="hidden px-5 py-2.5 font-medium md:table-cell">Name</th>
                  <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Groups</th>
                  <th className="px-5 py-2.5 font-medium">Status</th>
                  <th className="hidden px-5 py-2.5 font-medium lg:table-cell">Added</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {page.data.map((row) => (
                  <tr key={row.id} onClick={() => setSelected(row)} className="cursor-pointer hover:bg-surface-2">
                    <td className="px-5 py-3 font-mono text-xs text-text">{row.email}</td>
                    <td className="hidden max-w-[12rem] truncate px-5 py-3 text-text md:table-cell">
                      {[row.first_name, row.last_name].filter(Boolean).join(' ') || '-'}
                    </td>
                    <td className="hidden px-5 py-3 sm:table-cell">
                      <div className="flex flex-wrap gap-1">
                        {row.groups.length === 0 && <span className="text-xs text-muted">-</span>}
                        {row.groups.map((g) => (
                          <span key={g.id} className="rounded-md bg-surface-2 px-1.5 py-0.5 text-xs text-muted">
                            {g.name}
                          </span>
                        ))}
                      </div>
                    </td>
                    <td className="px-5 py-3">
                      <StatusPill {...PILL[row.subscribed ? 'subscribed' : 'unsubscribed']} />
                    </td>
                    <td className="hidden px-5 py-3 text-xs text-muted lg:table-cell">{formatDate(row.created_at)}</td>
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
            noun={['contact', 'contacts']}
          />
        </>
      )}

      <AddContactModal
        open={addOpen}
        onClose={() => setAddOpen(false)}
        groups={groups}
        onCreated={() => { setAddOpen(false); reload() }}
      />

      <EditContactSlideOver
        contact={selected}
        groups={groups}
        onClose={() => setSelected(null)}
        onChanged={() => { setSelected(null); reload() }}
      />

      <ImportSlideOver
        open={importOpen}
        groups={groups}
        onClose={() => setImportOpen(false)}
        onImported={reload}
      />

      <GroupsSlideOver
        open={groupsOpen}
        groups={groups}
        onClose={() => setGroupsOpen(false)}
        onChanged={() => { loadGroups(); reload() }}
      />

      <SegmentsSlideOver
        open={segmentsOpen}
        segments={segments}
        groups={groups}
        propertyKeys={propertyKeys}
        onClose={() => setSegmentsOpen(false)}
        onChanged={loadSegments}
      />
    </ViewportPage>
  )
}

function firstError(err, fallback) {
  const errors = err.response?.data?.errors
  return (errors && Object.values(errors)[0]?.[0]) || err.response?.data?.message || fallback
}

// Key/value rows for a contact's custom properties. Keys are sanitised on
// blur to the API's charset so the author sees what will be stored.
function PropertiesEditor({ rows, onChange }) {
  function update(i, patch) {
    onChange(rows.map((r, j) => (j === i ? { ...r, ...patch } : r)))
  }
  return (
    <div className="space-y-2">
      {rows.map((row, i) => {
        const reserved = RESERVED_KEYS.includes(toPropertyKey(row.key))
        return (
          <div key={i} className="flex items-center gap-2">
            <div className="w-2/5 shrink-0">
              <Input
                size="sm"
                value={row.key}
                onChange={(e) => update(i, { key: e.target.value })}
                onBlur={(e) => update(i, { key: toPropertyKey(e.target.value) })}
                placeholder="city"
                className={`font-mono ${reserved ? 'border-danger' : ''}`}
                aria-label="Property name"
              />
            </div>
            <Input
              size="sm"
              value={row.value}
              onChange={(e) => update(i, { value: e.target.value })}
              placeholder="London"
              maxLength={255}
              aria-label="Property value"
            />
            <button
              type="button"
              onClick={() => onChange(rows.filter((_, j) => j !== i))}
              className="shrink-0 text-muted hover:text-danger"
              aria-label="Remove property"
            >
              <X className="h-4 w-4" />
            </button>
          </div>
        )
      })}
      {rows.some((r) => RESERVED_KEYS.includes(toPropertyKey(r.key))) && (
        <p className="text-xs text-danger">first_name, last_name and email are built-in fields - set them above.</p>
      )}
      <div className="flex items-center justify-between">
        {rows.length < MAX_PROPERTIES ? (
          <button
            type="button"
            onClick={() => onChange([...rows, { key: '', value: '' }])}
            className="text-xs text-accent hover:underline"
          >
            + Add property
          </button>
        ) : (
          <span className="text-xs text-muted">Up to {MAX_PROPERTIES} properties.</span>
        )}
        <span className="text-xs text-muted">
          Use <span className="font-mono">{'{{key}}'}</span> in a broadcast
        </span>
      </div>
    </div>
  )
}

function AddContactModal({ open, onClose, groups, onCreated }) {
  const [form, setForm] = useState({ email: '', first_name: '', last_name: '' })
  const [properties, setProperties] = useState([])
  const [groupIds, setGroupIds] = useState([])
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.value }))

  useEffect(() => {
    if (open) {
      setForm({ email: '', first_name: '', last_name: '' })
      setProperties([])
      setGroupIds([])
      setError('')
    }
  }, [open])

  async function submit(e) {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      await api.post('/contacts', { ...form, properties: rowsToProperties(properties), group_ids: groupIds })
      onCreated()
    } catch (err) {
      setError(firstError(err, 'Could not add the contact.'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={open} onClose={onClose} title="Add a contact">
      <form onSubmit={submit} className="space-y-4">
        {error && (
          <p className="flex items-center gap-1.5 text-sm text-danger">
            <AlertCircle className="h-4 w-4 shrink-0" /> {error}
          </p>
        )}
        <Field label="Email address">
          <Input type="email" value={form.email} onChange={set('email')} placeholder="user@example.com" autoFocus required />
        </Field>
        <div className="grid grid-cols-2 gap-3">
          <Field label="First name" hint="optional">
            <Input value={form.first_name} onChange={set('first_name')} />
          </Field>
          <Field label="Last name" hint="optional">
            <Input value={form.last_name} onChange={set('last_name')} />
          </Field>
        </div>
        <Field label="Groups">
          <GroupPills
            groups={groups}
            selected={groupIds}
            onToggle={(id) => setGroupIds((ids) => (ids.includes(id) ? ids.filter((x) => x !== id) : [...ids, id]))}
          />
        </Field>
        <Field label="Properties" hint="Anything else you know about them - city, plan, order count.">
          <PropertiesEditor rows={properties} onChange={setProperties} />
        </Field>
        <div className="flex justify-end gap-2">
          <Button type="button" variant="ghost" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy}>{busy ? 'Adding…' : 'Add contact'}</Button>
        </div>
      </form>
    </Modal>
  )
}

function EditContactSlideOver({ contact, groups, onClose, onChanged }) {
  const [form, setForm] = useState({ first_name: '', last_name: '' })
  const [properties, setProperties] = useState([])
  const [groupIds, setGroupIds] = useState([])
  const [subscribed, setSubscribed] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    if (contact) {
      setForm({ first_name: contact.first_name || '', last_name: contact.last_name || '' })
      setProperties(propertiesToRows(contact.properties))
      setGroupIds(contact.groups.map((g) => g.id))
      setSubscribed(contact.subscribed)
      setError('')
    }
  }, [contact])

  async function save() {
    setBusy(true)
    setError('')
    try {
      await api.patch(`/contacts/${contact.id}`, {
        first_name: form.first_name || null,
        last_name: form.last_name || null,
        properties: rowsToProperties(properties),
        subscribed,
        group_ids: groupIds,
      })
      onChanged()
    } catch (err) {
      setError(firstError(err, 'Could not save the contact.'))
    } finally {
      setBusy(false)
    }
  }

  async function remove() {
    if (!confirm(`Delete ${contact.email}? This cannot be undone.`)) return
    await api.delete(`/contacts/${contact.id}`)
    onChanged()
  }

  return (
    <SlideOver open={!!contact} onClose={onClose} title="Contact details">
      {contact && (
        <div className="space-y-4 text-sm">
          {error && (
            <p className="flex items-center gap-1.5 text-sm text-danger">
              <AlertCircle className="h-4 w-4 shrink-0" /> {error}
            </p>
          )}
          <div>
            <div className="mb-1 text-xs text-muted">Email</div>
            <span className="font-mono text-text">{contact.email}</span>
          </div>
          <div className="grid grid-cols-2 gap-3">
            <Field label="First name">
              <Input value={form.first_name} onChange={(e) => setForm((f) => ({ ...f, first_name: e.target.value }))} />
            </Field>
            <Field label="Last name">
              <Input value={form.last_name} onChange={(e) => setForm((f) => ({ ...f, last_name: e.target.value }))} />
            </Field>
          </div>
          <Field label="Groups">
            <GroupPills
              groups={groups}
              selected={groupIds}
              onToggle={(id) => setGroupIds((ids) => (ids.includes(id) ? ids.filter((x) => x !== id) : [...ids, id]))}
            />
          </Field>
          <Field label="Properties">
            <PropertiesEditor rows={properties} onChange={setProperties} />
          </Field>
          <div className="flex items-center justify-between rounded-lg bg-surface-2 px-3 py-2.5">
            <div>
              <div className="text-sm text-text">Subscribed</div>
              <div className="text-xs text-muted">Unsubscribed contacts are skipped by broadcasts.</div>
            </div>
            <Toggle checked={subscribed} onChange={setSubscribed} />
          </div>
          <div className="text-xs text-muted">Added {formatDate(contact.created_at)}</div>
          <div className="flex items-center justify-between pt-2">
            <button onClick={remove} className="flex items-center gap-1.5 text-sm text-muted hover:text-danger">
              <Trash2 className="h-4 w-4" /> Delete
            </button>
            <Button onClick={save} disabled={busy}>{busy ? 'Saving…' : 'Save changes'}</Button>
          </div>
        </div>
      )}
    </SlideOver>
  )
}

function ImportSlideOver({ open, groups, onClose, onImported }) {
  const fileRef = useRef(null)
  const [rows, setRows] = useState(null)
  const [fileName, setFileName] = useState('')
  const [propertyColumns, setPropertyColumns] = useState([])
  const [groupIds, setGroupIds] = useState([])
  const [busy, setBusy] = useState(false)
  const [progress, setProgress] = useState(0)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    if (open) {
      setRows(null)
      setFileName('')
      setPropertyColumns([])
      setGroupIds([])
      setProgress(0)
      setResult(null)
      setError('')
    }
  }, [open])

  function parseFile(file) {
    setError('')
    Papa.parse(file, {
      header: true,
      skipEmptyLines: true,
      complete: ({ data, meta }) => {
        const fields = (meta.fields || []).map((f) => f.toLowerCase().trim())
        const emailKey = meta.fields?.[fields.findIndex((f) => f.includes('email'))]
        if (!emailKey) {
          setError('Could not find an email column. The CSV needs a header row with an "email" column.')
          return
        }
        const firstKey = meta.fields?.[fields.findIndex((f) => f.includes('first') || f === 'name')]
        const lastKey = meta.fields?.[fields.findIndex((f) => f.includes('last'))]
        // Every other column becomes a custom property, keyed by its
        // sanitised header (first 20, reserved names and clashes skipped).
        const extras = []
        for (const header of meta.fields || []) {
          if ([emailKey, firstKey, lastKey].includes(header)) continue
          const key = toPropertyKey(header)
          if (!key || RESERVED_KEYS.includes(key) || extras.some((e) => e.key === key)) continue
          extras.push({ header, key })
          if (extras.length === MAX_PROPERTIES) break
        }
        const parsed = data
          .map((r) => {
            const properties = {}
            for (const { header, key } of extras) {
              const value = (r[header] || '').trim()
              if (value) properties[key] = value
            }
            return {
              email: (r[emailKey] || '').trim(),
              first_name: firstKey ? (r[firstKey] || '').trim() || null : null,
              last_name: lastKey ? (r[lastKey] || '').trim() || null : null,
              ...(Object.keys(properties).length ? { properties } : {}),
            }
          })
          .filter((r) => r.email)
        if (parsed.length === 0) {
          setError('No rows with an email address found in this file.')
          return
        }
        setRows(parsed)
        setFileName(file.name)
        setPropertyColumns(extras.map((e) => e.key))
      },
      error: () => setError('Could not read this file.'),
    })
  }

  async function runImport() {
    setBusy(true)
    setError('')
    const totals = { imported: 0, duplicates: 0, invalid: 0, skipped_over_limit: 0 }
    try {
      for (let i = 0; i < rows.length; i += IMPORT_CHUNK) {
        const chunk = rows.slice(i, i + IMPORT_CHUNK)
        const { data } = await api.post('/contacts/import', { contacts: chunk, group_ids: groupIds })
        for (const key of Object.keys(totals)) totals[key] += data.data[key]
        setProgress(Math.min(i + IMPORT_CHUNK, rows.length))
      }
      setResult(totals)
      onImported()
    } catch (err) {
      setError(firstError(err, 'Import failed part-way. Already-imported contacts are kept.'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <SlideOver open={open} onClose={onClose} title="Import contacts">
      <div className="space-y-4 text-sm">
        {error && (
          <p className="flex items-center gap-1.5 text-sm text-danger">
            <AlertCircle className="h-4 w-4 shrink-0" /> {error}
          </p>
        )}

        {result ? (
          <div className="space-y-3">
            <div className="rounded-lg bg-success-soft px-3 py-2.5 text-sm text-success">
              Imported {result.imported} contact{result.imported === 1 ? '' : 's'}.
            </div>
            <ul className="space-y-1 text-xs text-muted">
              {result.duplicates > 0 && <li>{result.duplicates} already existed (skipped)</li>}
              {result.invalid > 0 && <li>{result.invalid} invalid email{result.invalid === 1 ? '' : 's'} (skipped)</li>}
              {result.skipped_over_limit > 0 && (
                <li className="text-warning">
                  {result.skipped_over_limit} skipped - contact limit reached. Upgrade your marketing plan to import them.
                </li>
              )}
            </ul>
            <Button onClick={onClose} className="w-full">Done</Button>
          </div>
        ) : (
          <>
            <input
              ref={fileRef}
              type="file"
              accept=".csv,text/csv"
              className="hidden"
              onChange={(e) => {
                const file = e.target.files?.[0]
                e.target.value = ''
                if (file) parseFile(file)
              }}
            />
            <button
              type="button"
              onClick={() => fileRef.current?.click()}
              className="flex w-full flex-col items-center gap-2 rounded-xl border border-dashed border-border px-4 py-8 text-muted hover:border-accent hover:text-text"
            >
              <Upload className="h-5 w-5" />
              {rows ? (
                <span className="text-sm text-text">
                  {fileName} · {rows.length} row{rows.length === 1 ? '' : 's'}
                </span>
              ) : (
                <span className="text-sm">Choose a CSV file</span>
              )}
              <span className="text-xs">
                {propertyColumns.length > 0
                  ? `Extra columns become properties: ${propertyColumns.join(', ')}`
                  : 'Needs a header row with an email column. Name columns are picked up automatically; every other column becomes a property.'}
              </span>
            </button>

            <Field label="Add everyone to groups" hint="optional">
              <GroupPills
                groups={groups}
                selected={groupIds}
                onToggle={(id) => setGroupIds((ids) => (ids.includes(id) ? ids.filter((x) => x !== id) : [...ids, id]))}
              />
            </Field>

            {busy && (
              <div className="flex items-center gap-2 text-xs text-muted">
                <Spinner className="h-4 w-4" /> Importing {progress}/{rows?.length}…
              </div>
            )}

            <Button onClick={runImport} disabled={!rows || busy} className="w-full">
              {busy ? 'Importing…' : rows ? `Import ${rows.length} contact${rows.length === 1 ? '' : 's'}` : 'Import'}
            </Button>
          </>
        )}
      </div>
    </SlideOver>
  )
}

function GroupsSlideOver({ open, groups, onClose, onChanged }) {
  const [name, setName] = useState('')
  const [editingId, setEditingId] = useState(null)
  const [editName, setEditName] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    if (open) {
      setName('')
      setEditingId(null)
      setError('')
    }
  }, [open])

  async function create(e) {
    e.preventDefault()
    if (!name.trim()) return
    setBusy(true)
    setError('')
    try {
      await api.post('/contact-groups', { name })
      setName('')
      onChanged()
    } catch (err) {
      setError(firstError(err, 'Could not create the group.'))
    } finally {
      setBusy(false)
    }
  }

  async function rename(id) {
    setBusy(true)
    setError('')
    try {
      await api.patch(`/contact-groups/${id}`, { name: editName })
      setEditingId(null)
      onChanged()
    } catch (err) {
      setError(firstError(err, 'Could not rename the group.'))
    } finally {
      setBusy(false)
    }
  }

  async function remove(group) {
    if (!confirm(`Delete "${group.name}"? Contacts in it are kept - they just leave the group.`)) return
    await api.delete(`/contact-groups/${group.id}`)
    onChanged()
  }

  return (
    <SlideOver open={open} onClose={onClose} title="Manage groups">
      <div className="space-y-4 text-sm">
        <p className="text-xs text-muted">
          Groups are labels you define - like &quot;FB Leads&quot; or &quot;Customers&quot;. A contact can be in several groups at once.
        </p>
        {error && (
          <p className="flex items-center gap-1.5 text-sm text-danger">
            <AlertCircle className="h-4 w-4 shrink-0" /> {error}
          </p>
        )}
        <form onSubmit={create} className="flex gap-2">
          <Input size="sm" value={name} onChange={(e) => setName(e.target.value)} placeholder="New group name" />
          <Button type="submit" size="sm" disabled={busy || !name.trim()}>
            <Plus className="h-4 w-4" /> Add
          </Button>
        </form>

        {groups.length === 0 ? (
          <p className="py-6 text-center text-xs text-muted">No groups yet.</p>
        ) : (
          <ul className="divide-y divide-border">
            {groups.map((g) => (
              <li key={g.id} className="flex items-center justify-between gap-2 py-2.5">
                {editingId === g.id ? (
                  <div className="flex flex-1 items-center gap-2">
                    <Input size="sm" value={editName} onChange={(e) => setEditName(e.target.value)} autoFocus />
                    <Button size="sm" onClick={() => rename(g.id)} disabled={busy}>Save</Button>
                    <Button size="sm" variant="ghost" onClick={() => setEditingId(null)}>Cancel</Button>
                  </div>
                ) : (
                  <>
                    <div>
                      <div className="text-sm text-text">{g.name}</div>
                      <div className="text-xs text-muted">
                        {g.contacts_count} contact{g.contacts_count === 1 ? '' : 's'}
                      </div>
                    </div>
                    <div className="flex items-center gap-2">
                      <button
                        onClick={() => { setEditingId(g.id); setEditName(g.name) }}
                        className="text-muted hover:text-text"
                        aria-label={`Rename ${g.name}`}
                      >
                        <Pencil className="h-4 w-4" />
                      </button>
                      <button onClick={() => remove(g)} className="text-muted hover:text-danger" aria-label={`Delete ${g.name}`}>
                        <Trash2 className="h-4 w-4" />
                      </button>
                    </div>
                  </>
                )}
              </li>
            ))}
          </ul>
        )}
      </div>
    </SlideOver>
  )
}

// ---------------------------------------------------------------- segments

const BASE_FIELDS = [
  { value: 'email', label: 'Email' },
  { value: 'first_name', label: 'First name' },
  { value: 'last_name', label: 'Last name' },
  { value: 'group', label: 'Group' },
  { value: 'subscribed', label: 'Subscription' },
]
const OPS = {
  text: [
    ['eq', 'is'],
    ['neq', 'is not'],
    ['contains', 'contains'],
    ['starts_with', 'starts with'],
    ['ends_with', 'ends with'],
    ['is_set', 'is set'],
    ['is_empty', 'is empty'],
  ],
  group: [
    ['in_group', 'is in'],
    ['not_in_group', 'is not in'],
  ],
  subscribed: [
    ['is_subscribed', 'is subscribed'],
    ['is_unsubscribed', 'is unsubscribed'],
  ],
}
const VALUE_OPS = new Set(['eq', 'neq', 'contains', 'starts_with', 'ends_with', 'in_group', 'not_in_group'])
const MAX_CONDITIONS = 10

function kindOf(field) {
  return field === 'group' ? 'group' : field === 'subscribed' ? 'subscribed' : 'text'
}
function emptyCondition() {
  return { field: 'email', op: 'contains', value: '' }
}
function conditionComplete(c) {
  return c.field && c.op && (!VALUE_OPS.has(c.op) || String(c.value ?? '').trim() !== '')
}

function SegmentsSlideOver({ open, segments, groups, propertyKeys, onClose, onChanged }) {
  const [editing, setEditing] = useState(null) // null = list; {id|null, name, match, conditions}
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [count, setCount] = useState(null)

  useEffect(() => {
    if (open) {
      setEditing(null)
      setError('')
    }
  }, [open])

  const fields = [...BASE_FIELDS, ...propertyKeys.map((k) => ({ value: `properties.${k}`, label: `Property: ${k}` }))]

  // Live count while building - only once every row is complete.
  useEffect(() => {
    if (!editing) return
    if (editing.conditions.length === 0 || !editing.conditions.every(conditionComplete)) {
      setCount(null)
      return
    }
    const rules = { match: editing.match, conditions: editing.conditions }
    const t = setTimeout(
      () => api.post('/segments/count', { rules }).then((r) => setCount(r.data.data)).catch(() => setCount(null)),
      300,
    )
    return () => clearTimeout(t)
  }, [editing])

  function startNew() {
    setError('')
    setCount(null)
    setEditing({ id: null, name: '', match: 'all', conditions: [emptyCondition()] })
  }

  function startEdit(segment) {
    setError('')
    setCount(null)
    setEditing({
      id: segment.id,
      name: segment.name,
      match: segment.rules?.match || 'all',
      conditions: (segment.rules?.conditions || []).map((c) => ({ ...c, value: c.value ?? '' })),
    })
  }

  function updateCondition(i, patch) {
    setEditing((e) => ({ ...e, conditions: e.conditions.map((c, j) => (j === i ? { ...c, ...patch } : c)) }))
  }

  function changeField(i, field) {
    const kind = kindOf(field)
    updateCondition(i, { field, op: OPS[kind][0][0], value: kind === 'group' ? String(groups[0]?.id ?? '') : '' })
  }

  async function save() {
    setBusy(true)
    setError('')
    const body = {
      name: editing.name,
      rules: {
        match: editing.match,
        conditions: editing.conditions.map((c) => (VALUE_OPS.has(c.op) ? c : { field: c.field, op: c.op })),
      },
    }
    try {
      if (editing.id) await api.patch(`/segments/${editing.id}`, body)
      else await api.post('/segments', body)
      onChanged()
      setEditing(null)
    } catch (err) {
      setError(firstError(err, 'Could not save the segment.'))
    } finally {
      setBusy(false)
    }
  }

  async function remove(segment) {
    if (!confirm(`Delete "${segment.name}"? Broadcasts that target it lose their audience; contacts are untouched.`)) return
    await api.delete(`/segments/${segment.id}`)
    onChanged()
  }

  return (
    <SlideOver open={open} onClose={onClose} title={editing ? (editing.id ? 'Edit segment' : 'New segment') : 'Segments'}>
      <div className="space-y-4 text-sm">
        {error && (
          <p className="flex items-center gap-1.5 text-sm text-danger">
            <AlertCircle className="h-4 w-4 shrink-0" /> {error}
          </p>
        )}

        {!editing ? (
          <>
            <p className="text-xs text-muted">
              A segment is a saved rule - &ldquo;city is London and not in group Customers&rdquo; - evaluated
              live every time you use it, so it always reflects your current contacts.
            </p>
            <Button onClick={startNew} size="sm">
              <Plus className="h-4 w-4" /> New segment
            </Button>
            {segments.length === 0 ? (
              <p className="py-6 text-center text-xs text-muted">No segments yet.</p>
            ) : (
              <ul className="divide-y divide-border">
                {segments.map((s) => (
                  <li key={s.id} className="flex items-center justify-between gap-2 py-2.5">
                    <div className="min-w-0">
                      <div className="truncate text-sm text-text">{s.name}</div>
                      <div className="text-xs text-muted">
                        {s.contacts_count === null ? 'rules need attention' : `${s.contacts_count} contact${s.contacts_count === 1 ? '' : 's'}`}
                        {' · '}
                        {s.rules?.conditions?.length ?? 0} rule{(s.rules?.conditions?.length ?? 0) === 1 ? '' : 's'}
                      </div>
                    </div>
                    <div className="flex shrink-0 items-center gap-2">
                      <button onClick={() => startEdit(s)} className="text-muted hover:text-text" aria-label={`Edit ${s.name}`}>
                        <Pencil className="h-4 w-4" />
                      </button>
                      <button onClick={() => remove(s)} className="text-muted hover:text-danger" aria-label={`Delete ${s.name}`}>
                        <Trash2 className="h-4 w-4" />
                      </button>
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </>
        ) : (
          <>
            <Field label="Name">
              <Input value={editing.name} onChange={(e) => setEditing((s) => ({ ...s, name: e.target.value }))} placeholder="KL customers" maxLength={60} autoFocus />
            </Field>

            <div>
              <div className="mb-1.5 text-sm font-medium text-text">Contacts matching</div>
              <div className="flex gap-1.5">
                {[
                  { value: 'all', label: 'all of these' },
                  { value: 'any', label: 'any of these' },
                ].map((opt) => (
                  <button
                    key={opt.value}
                    type="button"
                    onClick={() => setEditing((s) => ({ ...s, match: opt.value }))}
                    className={`h-8 rounded-lg px-3 text-sm transition-colors ${
                      editing.match === opt.value ? 'bg-accent-soft text-accent font-medium' : 'text-muted hover:bg-surface'
                    }`}
                  >
                    {opt.label}
                  </button>
                ))}
              </div>
            </div>

            <div className="space-y-2">
              {editing.conditions.map((c, i) => {
                const kind = kindOf(c.field)
                return (
                  <div key={i} className="space-y-2 rounded-lg border border-border p-2.5">
                    <div className="flex items-center gap-2">
                      <Select value={c.field} onChange={(e) => changeField(i, e.target.value)} aria-label="Field">
                        {fields.map((f) => (
                          <option key={f.value} value={f.value}>{f.label}</option>
                        ))}
                      </Select>
                      <Select value={c.op} onChange={(e) => updateCondition(i, { op: e.target.value })} aria-label="Condition">
                        {OPS[kind].map(([value, label]) => (
                          <option key={value} value={value}>{label}</option>
                        ))}
                      </Select>
                      {editing.conditions.length > 1 && (
                        <button type="button" onClick={() => setEditing((s) => ({ ...s, conditions: s.conditions.filter((_, j) => j !== i) }))} className="shrink-0 text-muted hover:text-danger" aria-label="Remove condition">
                          <X className="h-4 w-4" />
                        </button>
                      )}
                    </div>
                    {VALUE_OPS.has(c.op) && kind === 'group' && (
                      <Select value={String(c.value)} onChange={(e) => updateCondition(i, { value: e.target.value })} aria-label="Group">
                        {groups.length === 0 && <option value="">No groups yet</option>}
                        {groups.map((g) => (
                          <option key={g.id} value={g.id}>{g.name}</option>
                        ))}
                      </Select>
                    )}
                    {VALUE_OPS.has(c.op) && kind === 'text' && (
                      <Input value={c.value} onChange={(e) => updateCondition(i, { value: e.target.value })} placeholder="Value (not case-sensitive)" maxLength={255} aria-label="Value" />
                    )}
                  </div>
                )
              })}
              {editing.conditions.length < MAX_CONDITIONS && (
                <button
                  type="button"
                  onClick={() => setEditing((s) => ({ ...s, conditions: [...s.conditions, emptyCondition()] }))}
                  className="text-xs text-accent hover:underline"
                >
                  + Add condition
                </button>
              )}
            </div>

            <div className="rounded-lg bg-surface-2 px-3 py-2.5 text-sm">
              <span className="text-muted">Matches </span>
              <span className="font-medium text-text">
                {count === null ? '…' : `${count.count} contact${count.count === 1 ? '' : 's'}`}
              </span>
              {count !== null && (
                <span className="text-muted"> · {count.subscribed} subscribed (who a broadcast would reach)</span>
              )}
            </div>

            <div className="flex justify-end gap-2">
              <Button variant="ghost" onClick={() => setEditing(null)} disabled={busy}>Cancel</Button>
              <Button onClick={save} disabled={busy || !editing.name.trim() || !editing.conditions.every(conditionComplete)}>
                {busy ? 'Saving…' : editing.id ? 'Save changes' : 'Create segment'}
              </Button>
            </div>
          </>
        )}
      </div>
    </SlideOver>
  )
}
