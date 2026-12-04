import { useCallback, useEffect, useState } from 'react'
import { ShieldBan } from 'lucide-react'
import api from '../../lib/api'
import { Button, EmptyState, Field, Input, Modal, PageHeader } from '../../components/ui'
import SkeletonGroup, { SkeletonTable } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import usePerPage from '../../lib/usePerPage'
import Pager from '../../components/Pager'
import TableCard, { STICKY_HEAD, ViewportPage } from '../../components/TableCard'
import { formatDate } from '../../lib/dates'

// Permanent signup bans. Only a hash of each address is stored, so the list
// shows a masked hint and search needs the EXACT address (it is hashed the
// same way registration hashes it - +tags and Gmail dots fold together).
export default function SuperadminBans() {
  const [page, setPage] = useState(null)
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('superadminBans', 25)
  const [search, setSearch] = useState('')
  const [adding, setAdding] = useState(false)
  const [lifting, setLifting] = useState(null)
  const gate = useSkeletonGate(!!page)

  const load = useCallback(() => {
    const params = { page: pageNum, per_page: perPage }
    if (search.trim()) params.email = search.trim()
    return api.get('/superadmin/bans', { params }).then((r) => setPage(r.data))
  }, [pageNum, perPage, search])

  useEffect(() => {
    const t = setTimeout(load, search ? 300 : 0)
    return () => clearTimeout(t)
  }, [load, search])

  return (
    <ViewportPage>
      <PageHeader
        title="Bans"
        description="Email addresses that can never be used to create an account"
        action={<Button onClick={() => setAdding(true)}>Ban an email</Button>}
      />

      <div className="mb-4">
        <Input
          value={search}
          onChange={(e) => {
            setSearch(e.target.value)
            setPageNum(1)
          }}
          placeholder="Check an exact email address..."
          className="max-w-sm"
        />
      </div>

      {!gate.ready ? (
        gate.showSkeleton && (
          <SkeletonGroup>
            <SkeletonTable cols={4} rows={6} />
          </SkeletonGroup>
        )
      ) : page.data.length === 0 ? (
        <EmptyState
          icon={ShieldBan}
          title={search ? 'Not banned' : 'No banned emails'}
          description={
            search
              ? 'That address is free to sign up.'
              : 'Ban an address here, or tick "ban" when deleting a user.'
          }
        />
      ) : (
        <>
          <TableCard>
            <table className="w-full text-sm">
              <thead className={STICKY_HEAD}>
                <tr className="border-b border-border text-left text-xs text-muted">
                  <th className="px-5 py-2.5 font-medium">Email</th>
                  <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Reason</th>
                  <th className="hidden px-5 py-2.5 font-medium md:table-cell">Banned</th>
                  <th className="px-5 py-2.5" />
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {page.data.map((b) => (
                  <tr key={b.id}>
                    <td className="px-5 py-3 font-mono text-xs text-text">{b.email_hint}</td>
                    <td className="hidden max-w-xs truncate px-5 py-3 text-muted sm:table-cell">
                      {b.reason || '-'}
                    </td>
                    <td className="hidden px-5 py-3 text-xs text-muted md:table-cell">
                      {formatDate(b.created_at)}
                      {b.banned_by && ` · ${b.banned_by.name}`}
                    </td>
                    <td className="px-5 py-3 text-right">
                      <Button size="sm" variant="ghost" onClick={() => setLifting(b)}>
                        Unban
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
            noun={['ban', 'bans']}
          />
        </>
      )}

      <BanModal
        open={adding}
        onClose={() => setAdding(false)}
        onBanned={() => {
          setAdding(false)
          load()
        }}
      />
      <UnbanModal
        ban={lifting}
        onClose={() => setLifting(null)}
        onLifted={() => {
          setLifting(null)
          load()
        }}
      />
    </ViewportPage>
  )
}

function BanModal({ open, onClose, onBanned }) {
  const [email, setEmail] = useState('')
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  function close() {
    setEmail('')
    setReason('')
    setError('')
    onClose()
  }

  async function submit(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      await api.post('/superadmin/bans', { email: email.trim(), reason: reason || null })
      setEmail('')
      setReason('')
      onBanned()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not ban the address.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={open} onClose={close} title="Ban an email address">
      {error && <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      <form onSubmit={submit} className="space-y-4">
        <Field label="Email" hint="For an address with an account, delete the user and tick ban instead.">
          <Input type="email" value={email} onChange={(e) => setEmail(e.target.value)} required />
        </Field>
        <Field label="Reason">
          <Input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} />
        </Field>
        <div className="flex justify-end gap-2">
          <Button type="button" variant="ghost" onClick={close}>
            Cancel
          </Button>
          <Button type="submit" variant="danger" disabled={busy || !email.trim()}>
            {busy ? 'Banning...' : 'Ban address'}
          </Button>
        </div>
      </form>
    </Modal>
  )
}

function UnbanModal({ ban, onClose, onLifted }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  async function lift() {
    setError('')
    setBusy(true)
    try {
      await api.delete(`/superadmin/bans/${ban.id}`)
      onLifted()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not lift the ban.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={!!ban} onClose={onClose} title={`Unban ${ban?.email_hint}?`}>
      {error && <div className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
      <p className="mb-4 text-sm text-muted">The address will be able to create a new account again.</p>
      <div className="flex justify-end gap-2">
        <Button variant="ghost" onClick={onClose}>
          Cancel
        </Button>
        <Button disabled={busy} onClick={lift}>
          {busy ? 'Lifting...' : 'Unban'}
        </Button>
      </div>
    </Modal>
  )
}
