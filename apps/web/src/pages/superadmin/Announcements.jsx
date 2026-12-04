import { useEffect, useState } from 'react'
import { Megaphone, Plus, Send, TestTube2, Trash2 } from 'lucide-react'
import api from '../../lib/api'
import { Button, EmptyState, Field, Input, Modal, PageHeader } from '../../components/ui'
import SkeletonGroup, { SkeletonTable } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import { formatDateTimeShort } from '../../lib/dates'
import StatusPill from '../../components/StatusPill'
import usePerPage from '../../lib/usePerPage'
import Pager from '../../components/Pager'
import TableCard, { STICKY_HEAD, ViewportPage } from '../../components/TableCard'

// Product announcements from Sendscape to its own opted-in users.
//
// Deliberately not the Broadcasts UI: this audience is users, not contacts,
// and the send goes through the platform mailer rather than the customer send
// pipeline. Everything here is operator-only.
const PILL = {
  draft: { status: 'pending', label: 'Draft' },
  sending: { status: 'pending', label: 'Sending' },
  sent: { status: 'active', label: 'Sent' },
  failed: { status: 'failed', label: 'Failed' },
}

export default function SuperadminAnnouncements() {
  const [page, setPage] = useState(null)
  const [pageNum, setPageNum] = useState(1)
  const [perPage, setPerPage] = usePerPage('saAnnouncements', 25)
  const [audience, setAudience] = useState(null)
  const [composeOpen, setComposeOpen] = useState(false)
  const [editing, setEditing] = useState(null)
  const [confirming, setConfirming] = useState(null)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const gate = useSkeletonGate(!!page)

  function reload() {
    api.get('/superadmin/announcements', { params: { page: pageNum, per_page: perPage } }).then((r) => setPage(r.data))
  }

  useEffect(reload, [pageNum, perPage])

  useEffect(() => {
    api.get('/superadmin/announcements/audience').then((r) => setAudience(r.data.data.count))
  }, [])

  async function testSend(a) {
    setError('')
    setNotice('')
    try {
      await api.post(`/superadmin/announcements/${a.id}/test`)
      setNotice(`Test copy of "${a.subject}" sent to you.`)
    } catch (err) {
      setError(err.response?.data?.message || 'Could not send the test.')
    }
  }

  async function send() {
    const a = confirming
    setConfirming(null)
    setError('')
    setNotice('')
    try {
      await api.post(`/superadmin/announcements/${a.id}/send`)
      setNotice(`"${a.subject}" is on its way.`)
      reload()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not start the send.')
    }
  }

  async function remove(a) {
    setError('')
    try {
      await api.delete(`/superadmin/announcements/${a.id}`)
      reload()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not delete the draft.')
    }
  }

  if (!gate.ready) {
    return gate.showSkeleton ? (
      <SkeletonGroup>
        <SkeletonTable cols={4} rows={5} />
      </SkeletonGroup>
    ) : null
  }

  const rows = page.data

  return (
    <ViewportPage>
      <PageHeader
        title="Announcements"
        description={
          audience === null
            ? 'Product email from Sendscape to opted-in users.'
            : `Product email from Sendscape. ${audience.toLocaleString()} ${
                audience === 1 ? 'user has' : 'users have'
              } opted in.`
        }
        action={
          <Button
            onClick={() => {
              setEditing(null)
              setComposeOpen(true)
            }}
          >
            <Plus className="h-4 w-4" /> New announcement
          </Button>
        }
      />

      {error && (
        <div className="mb-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>
      )}
      {notice && (
        <div className="mb-4 rounded-lg bg-success-soft px-3 py-2 text-sm text-success">
          {notice}
        </div>
      )}

      {rows.length === 0 ? (
        <EmptyState
          icon={Megaphone}
          title="No announcements yet"
          description="Write one, send yourself a test copy, then send it to everyone who opted in."
        />
      ) : (
        <>
        <TableCard>
          <table className="w-full text-sm">
            <thead className={STICKY_HEAD}>
              <tr className="border-b border-border text-left text-xs text-muted">
                <th className="px-5 py-2.5 font-medium">Subject</th>
                <th className="px-5 py-2.5 font-medium">Status</th>
                <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Sent</th>
                <th className="px-5 py-2.5" />
              </tr>
            </thead>
            <tbody className="divide-y divide-border">
              {rows.map((a) => (
                <tr key={a.id}>
                  <td className="px-5 py-3">
                    <div className="font-medium text-text">{a.subject}</div>
                    <div className="text-xs text-muted">
                      {a.sent_at
                        ? formatDateTimeShort(a.sent_at)
                        : `Drafted ${formatDateTimeShort(a.created_at)}`}
                      {a.author ? ` · ${a.author}` : ''}
                    </div>
                  </td>
                  <td className="px-5 py-3">
                    <StatusPill {...(PILL[a.status] ?? { status: a.status })} />
                  </td>
                  <td className="hidden px-5 py-3 text-muted sm:table-cell">
                    {a.status === 'draft'
                      ? '—'
                      : `${a.sent_count.toLocaleString()} / ${a.total_recipients.toLocaleString()}`}
                  </td>
                  <td className="px-5 py-3">
                    <div className="flex justify-end gap-2">
                      <Button variant="ghost" size="sm" onClick={() => testSend(a)}>
                        <TestTube2 className="h-4 w-4" /> Test
                      </Button>
                      {a.status === 'draft' && (
                        <>
                          <Button variant="outline" size="sm" onClick={() => setConfirming(a)}>
                            <Send className="h-4 w-4" /> Send
                          </Button>
                          <Button variant="ghost" size="sm" onClick={() => remove(a)}>
                            <Trash2 className="h-4 w-4 text-danger" />
                          </Button>
                        </>
                      )}
                    </div>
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
          noun={['announcement', 'announcements']}
        />
        </>
      )}

      <ComposeModal
        open={composeOpen}
        announcement={editing}
        onClose={() => setComposeOpen(false)}
        onSaved={() => {
          setComposeOpen(false)
          reload()
        }}
      />

      <ConfirmSendModal
        announcement={confirming}
        audience={audience}
        onClose={() => setConfirming(null)}
        onConfirm={send}
      />
    </ViewportPage>
  )
}

function ComposeModal({ open, announcement, onClose, onSaved }) {
  const [subject, setSubject] = useState('')
  const [html, setHtml] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    if (!open) return
    setSubject(announcement?.subject ?? '')
    setHtml(announcement?.html ?? '')
    setError('')
  }, [open, announcement])

  async function save() {
    setBusy(true)
    setError('')
    try {
      if (announcement) {
        await api.patch(`/superadmin/announcements/${announcement.id}`, { subject, html })
      } else {
        await api.post('/superadmin/announcements', { subject, html })
      }
      onSaved()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not save the announcement.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={open} onClose={busy ? undefined : onClose} title="New announcement" size="xl">
      {error && (
        <div className="mb-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>
      )}

      <div className="space-y-4">
        <Field label="Subject">
          <Input
            value={subject}
            onChange={(e) => setSubject(e.target.value)}
            maxLength={255}
            autoFocus
          />
        </Field>

        <Field
          label="Body"
          hint="HTML. The unsubscribe footer and postal address are added automatically."
        >
          <textarea
            value={html}
            onChange={(e) => setHtml(e.target.value)}
            rows={14}
            className="w-full rounded-lg border border-border bg-bg px-3 py-2 font-mono text-xs text-text focus:outline-none focus:ring-2 focus:ring-accent/40"
            placeholder="<p>Hello,</p>"
          />
        </Field>
      </div>

      <div className="mt-5 flex justify-end gap-2">
        <Button variant="outline" onClick={onClose} disabled={busy}>
          Cancel
        </Button>
        <Button onClick={save} disabled={busy || !subject.trim() || !html.trim()}>
          {busy ? 'Saving…' : 'Save draft'}
        </Button>
      </div>
    </Modal>
  )
}

// Type-to-confirm, the same gesture as a domain delete: sending to every
// opted-in user is not undoable.
function ConfirmSendModal({ announcement, audience, onClose, onConfirm }) {
  const [typed, setTyped] = useState('')

  useEffect(() => {
    setTyped('')
  }, [announcement])

  if (!announcement) return null

  const matches = typed.trim().toLowerCase() === 'send'

  return (
    <Modal open onClose={onClose} title="Send to everyone who opted in?">
      <p className="mb-4 text-sm text-muted">
        <span className="font-medium text-text">{announcement.subject}</span> goes out to{' '}
        <span className="font-medium text-text">
          {(audience ?? 0).toLocaleString()} {audience === 1 ? 'user' : 'users'}
        </span>
        . Anyone who unsubscribes while it is going out is skipped automatically. There is no
        recall.
      </p>

      <Field hint="Type send to confirm">
        <Input value={typed} onChange={(e) => setTyped(e.target.value)} placeholder="send" />
      </Field>

      <div className="mt-5 flex justify-end gap-2">
        <Button variant="outline" onClick={onClose}>
          Cancel
        </Button>
        <Button onClick={onConfirm} disabled={!matches}>
          <Send className="h-4 w-4" /> Send now
        </Button>
      </div>
    </Modal>
  )
}
