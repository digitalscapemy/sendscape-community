import { useEffect, useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { ChevronRight, Download, ExternalLink, Lock, Palette, Search } from 'lucide-react'
import api from '../../lib/api'
import { Button, Card, Field, Input, PageHeader } from '../../components/ui'
import SkeletonGroup, { SkeletonTable } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import LoadError from '../../components/LoadError'
import StatusPill from '../../components/StatusPill'
import Toggle from '../../components/Toggle'
import { formatDateTimeShort } from '../../lib/dates'

// Sendscape's OWN emails - verification codes, receipts, alerts - not the
// customers' broadcasts. Defaults ship with the backend; editing writes an
// override, "Reset" goes back to the shipped copy.
const TABS = [
  { key: 'templates', label: 'Templates' },
  { key: 'branding', label: 'Branding' },
  { key: 'invoice', label: 'Invoice PDF' },
]

export default function SuperadminEmailTemplates() {
  const [params, setParams] = useSearchParams()
  const tab = TABS.some((t) => t.key === params.get('tab')) ? params.get('tab') : 'templates'

  return (
    <div>
      <PageHeader
        title="Email templates"
        description="The emails Sendscape sends to its own users. Every one carries the logo and branding below."
      />

      <div className="mb-5 flex gap-1 border-b border-border">
        {TABS.map((t) => (
          <button
            key={t.key}
            type="button"
            onClick={() => setParams(t.key === 'templates' ? {} : { tab: t.key })}
            className={`-mb-px border-b-2 px-3 py-2 text-sm font-medium transition-colors ${
              tab === t.key ? 'border-accent text-text' : 'border-transparent text-muted hover:text-text'
            }`}
          >
            {t.label}
          </button>
        ))}
      </div>

      {tab === 'templates' && <TemplateList />}
      {tab === 'branding' && <BrandingForm />}
      {tab === 'invoice' && <InvoicePreview />}
    </div>
  )
}

function TemplateList() {
  const [data, setData] = useState(null)
  const [failed, setFailed] = useState(null)
  const [query, setQuery] = useState('')
  const [error, setError] = useState('')
  const gate = useSkeletonGate(!!data)

  function load() {
    setFailed(null)
    api.get('/superadmin/email-templates').then((r) => setData(r.data)).catch((e) => setFailed(e))
  }
  useEffect(load, [])

  const groups = useMemo(() => {
    if (!data) return []
    const q = query.trim().toLowerCase()
    const rows = data.data.filter(
      (t) => !q || `${t.label} ${t.key} ${t.subject} ${t.description}`.toLowerCase().includes(q)
    )
    return Object.entries(data.categories)
      .map(([key, label]) => ({ key, label, rows: rows.filter((t) => t.category === key) }))
      .filter((g) => g.rows.length > 0)
  }, [data, query])

  async function toggle(t, enabled) {
    setError('')
    setData((d) => ({ ...d, data: d.data.map((x) => (x.key === t.key ? { ...x, enabled } : x)) }))
    try {
      await api.patch(`/superadmin/email-templates/${t.key}`, { enabled })
    } catch (err) {
      setError(err.response?.data?.message || 'Could not update the template.')
      load()
    }
  }

  if (failed) return <LoadError error={failed} onRetry={load} />
  if (!gate.ready) {
    return gate.showSkeleton ? (
      <SkeletonGroup>
        <SkeletonTable cols={3} rows={8} />
      </SkeletonGroup>
    ) : null
  }

  const customized = data.data.filter((t) => t.customized).length

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <p className="text-sm text-muted">
          {data.data.length} templates · {customized} customized
        </p>
        <div className="relative sm:w-72">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted" />
          <Input
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder="Search templates"
            className="pl-9"
          />
        </div>
      </div>

      {error && <div className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}

      {groups.length === 0 && <p className="text-sm text-muted">No template matches “{query}”.</p>}

      {groups.map((g) => (
        <section key={g.key}>
          <h2 className="mb-2 text-xs font-semibold uppercase tracking-wide text-muted">{g.label}</h2>
          <Card className="divide-y divide-border p-0">
            {g.rows.map((t) => (
              <div key={t.key} className="flex items-center gap-4 px-4 py-3 sm:px-5">
                <Link to={`/superadmin/email-templates/${t.key}`} className="group min-w-0 flex-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-medium text-text group-hover:text-accent">{t.label}</span>
                    {t.customized && <StatusPill status="customized" label="Customized" />}
                    {!t.enabled && <StatusPill status="disabled" label="Off" />}
                  </div>
                  <div className="mt-0.5 truncate text-sm text-muted">{t.subject}</div>
                  <div className="mt-0.5 font-mono text-[11px] text-muted/80">
                    {t.key}
                    {t.updated_at ? ` · edited ${formatDateTimeShort(t.updated_at)}` : ''}
                  </div>
                </Link>
                <div className="flex shrink-0 items-center gap-3">
                  {t.can_disable ? (
                    <Toggle checked={t.enabled} onChange={(v) => toggle(t, v)} />
                  ) : (
                    <span className="hidden items-center gap-1 text-xs text-muted sm:inline-flex" title="Required email - always sent">
                      <Lock className="h-3.5 w-3.5" /> Always sent
                    </span>
                  )}
                  <Link
                    to={`/superadmin/email-templates/${t.key}`}
                    className="rounded-md p-1 text-muted hover:bg-surface-2 hover:text-text"
                    aria-label={`Edit ${t.label}`}
                  >
                    <ChevronRight className="h-4 w-4" />
                  </Link>
                </div>
              </div>
            ))}
          </Card>
        </section>
      ))}
    </div>
  )
}

const BRAND_FIELDS = [
  { key: 'logo_url', label: 'Logo URL', hint: 'PNG on a transparent background, shown white-on-dark in the header at 148px wide. Use https.' },
  { key: 'accent_color', label: 'Accent colour', hint: 'Buttons and links. Hex, e.g. #6d28d9.' },
  { key: 'footer_text', label: 'Footer line', hint: 'The first line of every footer.' },
  { key: 'support_email', label: 'Support address', hint: 'Linked in every footer as "Questions?". Support mail is sent from it, and every reply comes back to it.' },
  { key: 'founder_name', label: 'Founder name', hint: 'Signs welcome and product news: "Mikhail from Sendscape".' },
  { key: 'founder_email', label: 'Founder address', hint: 'From address of welcome mail. Replies still go to the support address. Route it to a mailbox too.' },
  { key: 'support_name', label: 'Support name', hint: 'Signs pause, review, appeal and domain-move mail: "Wan from Sendscape". Security, billing and codes stay from the brand.' },
]

function BrandingForm() {
  const [data, setData] = useState(null)
  const [form, setForm] = useState({})
  const [failed, setFailed] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [preview, setPreview] = useState('')

  function load() {
    setFailed(null)
    api
      .get('/superadmin/email-branding')
      .then((r) => {
        setData(r.data.data)
        setForm(Object.fromEntries(BRAND_FIELDS.map((f) => [f.key, r.data.data.values[f.key] ?? ''])))
      })
      .catch((e) => setFailed(e))
  }
  useEffect(load, [])

  function loadPreview() {
    api
      .post('/superadmin/email-templates/account.welcome/preview', {})
      .then((r) => setPreview(r.data.data.html))
      .catch(() => {})
  }
  useEffect(loadPreview, [])

  async function save() {
    setBusy(true)
    setError('')
    setNotice('')
    try {
      const payload = Object.fromEntries(Object.entries(form).map(([k, v]) => [k, v.trim() === '' ? null : v.trim()]))
      const r = await api.patch('/superadmin/email-branding', payload)
      setData(r.data.data)
      setNotice('Branding saved. It applies to every email from now on, including mail already queued.')
      loadPreview()
    } catch (err) {
      setError(err.response?.data?.message || 'Could not save the branding.')
    } finally {
      setBusy(false)
    }
  }

  if (failed) return <LoadError error={failed} onRetry={load} />
  if (!data) return null

  const accent = /^#[0-9a-fA-F]{6}$/.test(form.accent_color) ? form.accent_color : data.defaults.accent_color
  const logo = form.logo_url || data.defaults.logo_url

  return (
    <div className="grid gap-6 lg:grid-cols-[minmax(0,420px)_1fr]">
      <Card className="space-y-4 self-start p-5">
        <div className="flex items-center gap-2 text-sm font-semibold text-text">
          <Palette className="h-4 w-4 text-accent" /> Brand chrome
        </div>

        <div className="flex items-center gap-3 rounded-lg p-4" style={{ background: '#150d2b' }}>
          <img src={logo} alt="Email logo" className="h-7 w-auto max-w-[180px]" onError={(e) => (e.currentTarget.style.opacity = 0.2)} />
        </div>

        {BRAND_FIELDS.map((f) => (
          <Field key={f.key} label={f.label} hint={f.hint}>
            <div className="flex gap-2">
              {f.key === 'accent_color' && (
                <input
                  type="color"
                  value={accent}
                  onChange={(e) => setForm({ ...form, accent_color: e.target.value })}
                  className="h-10 w-12 shrink-0 cursor-pointer rounded-lg border border-border bg-bg p-1"
                  aria-label="Pick accent colour"
                />
              )}
              <Input
                value={form[f.key] ?? ''}
                onChange={(e) => setForm({ ...form, [f.key]: e.target.value })}
                placeholder={data.defaults[f.key]}
              />
            </div>
          </Field>
        ))}

        {error && <div className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}
        {notice && <div className="rounded-lg bg-success-soft px-3 py-2 text-sm text-success">{notice}</div>}

        <div className="flex justify-end">
          <Button onClick={save} disabled={busy}>
            {busy ? 'Saving…' : 'Save branding'}
          </Button>
        </div>
        <p className="text-xs text-muted">Leave a field blank to use the default shown in grey.</p>
      </Card>

      <Card className="p-0">
        <div className="border-b border-border px-4 py-2.5 text-xs font-medium text-muted">
          Preview · Welcome email (saved branding)
        </div>
        <iframe title="Branding preview" sandbox="" srcDoc={preview} className="h-[720px] w-full rounded-b-xl bg-white" />
      </Card>
    </div>
  )
}

const INVOICE_VARIANTS = [
  { key: 'plan', label: 'Plan payment' },
  { key: 'discount', label: 'With promo discount' },
  { key: 'topup', label: 'Credit purchase' },
]

// The real invoice template rendered with a sample, unsaved payment - the
// same PDF customers download from Credits > Payments and get on receipts.
function InvoicePreview() {
  const [variant, setVariant] = useState('plan')
  const [url, setUrl] = useState('')
  const [configured, setConfigured] = useState(true)
  const [failed, setFailed] = useState(null)
  const [attempt, setAttempt] = useState(0)

  useEffect(() => {
    let objectUrl = ''
    let cancelled = false
    setFailed(null)
    api
      .get('/superadmin/invoice-preview', { params: { variant }, responseType: 'blob' })
      .then((r) => {
        if (cancelled) return
        objectUrl = URL.createObjectURL(new Blob([r.data], { type: 'application/pdf' }))
        setUrl(objectUrl)
        setConfigured(r.headers['x-invoice-configured'] !== '0')
      })
      .catch((e) => !cancelled && setFailed(e))
    return () => {
      cancelled = true
      if (objectUrl) URL.revokeObjectURL(objectUrl)
    }
  }, [variant, attempt])

  if (failed) return <LoadError error={failed} onRetry={() => setAttempt((n) => n + 1)} />

  return (
    <div className="space-y-4">
      {!configured && (
        <div className="rounded-lg bg-warning-soft px-3 py-2 text-sm text-warning">
          Seller registration number or address is not set. Customers cannot download invoices until both are
          set in{' '}
          <Link to="/superadmin/company-profile" className="font-medium underline">
            Company profile
          </Link>
          .
        </div>
      )}

      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div className="flex flex-wrap gap-1.5">
          {INVOICE_VARIANTS.map((v) => (
            <button
              key={v.key}
              type="button"
              onClick={() => setVariant(v.key)}
              className={`rounded-full border px-3 py-1 text-sm transition-colors ${
                variant === v.key
                  ? 'border-accent bg-accent/10 text-text'
                  : 'border-border text-muted hover:text-text'
              }`}
            >
              {v.label}
            </button>
          ))}
        </div>
        {url && (
          <div className="flex gap-3 text-sm">
            <a href={url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-muted hover:text-text">
              <ExternalLink className="h-4 w-4" /> Open
            </a>
            <a href={url} download={`invoice-sample-${variant}.pdf`} className="inline-flex items-center gap-1 text-muted hover:text-text">
              <Download className="h-4 w-4" /> Download
            </a>
          </div>
        )}
      </div>

      <Card className="p-0">
        <div className="border-b border-border px-4 py-2.5 text-xs font-medium text-muted">
          Preview · sample data, nothing is saved
        </div>
        {url ? (
          <iframe title="Invoice preview" src={url} className="h-[780px] w-full rounded-b-xl bg-white" />
        ) : (
          <div className="h-[780px]" />
        )}
      </Card>
    </div>
  )
}
