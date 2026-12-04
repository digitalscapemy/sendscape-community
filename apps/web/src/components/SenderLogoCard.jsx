import { useEffect, useRef, useState } from 'react'
import { CircleCheck, CircleX, RefreshCw, Trash2, Upload } from 'lucide-react'
import api from '../lib/api'
import { Button, Card, Input, Spinner } from './ui'
import StatusPill from './StatusPill'
import CopyableMono from './CopyableMono'

// BIMI: the logo inboxes show next to mail from this domain. Purely advisory -
// none of this gates sending or the domain's Verified state. We check DMARC
// and the BIMI record live but never write either (that is the customer's DNS).
export default function SenderLogoCard({ domain, canWrite, onDmarc }) {
  const [data, setData] = useState(null)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState([])
  const [vmc, setVmc] = useState('')
  const [vmcError, setVmcError] = useState('')
  const fileRef = useRef(null)

  function apply(next) {
    setData(next)
    setVmc(next.vmc_url || '')
    onDmarc?.(next.dmarc ?? null)
  }

  function load() {
    setLoading(true)
    return api
      .get(`/domains/${domain.id}/bimi`)
      .then((r) => apply(r.data.data))
      .catch(() => setErrors(['Could not check the BIMI records. Try again in a moment.']))
      .finally(() => setLoading(false))
  }

  useEffect(() => {
    load()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [domain.id])

  async function upload(e) {
    const file = e.target.files?.[0]
    e.target.value = ''
    if (!file) return
    setErrors([])
    if (file.size > 32 * 1024) {
      setErrors(['The file must be 32 KB or smaller.'])
      return
    }
    setBusy(true)
    try {
      const svg = await file.text()
      const r = await api.put(`/domains/${domain.id}/bimi/logo`, { svg })
      apply(r.data.data)
    } catch (err) {
      setErrors(err.response?.data?.errors?.svg || [err.response?.data?.message || 'Upload failed.'])
    } finally {
      setBusy(false)
    }
  }

  async function removeLogo() {
    if (!window.confirm('Remove the logo? Inboxes stop showing it once the BIMI record no longer resolves to a file.')) return
    setBusy(true)
    try {
      const r = await api.delete(`/domains/${domain.id}/bimi/logo`)
      apply(r.data.data)
    } finally {
      setBusy(false)
    }
  }

  async function saveVmc() {
    setVmcError('')
    setBusy(true)
    try {
      const r = await api.patch(`/domains/${domain.id}/bimi`, { vmc_url: vmc.trim() || null })
      apply(r.data.data)
    } catch (err) {
      setVmcError(err.response?.data?.errors?.vmc_url?.[0] || 'Could not save the certificate URL.')
    } finally {
      setBusy(false)
    }
  }

  const dmarc = data?.dmarc
  const record = data?.bimi_record
  const recordState = !data?.has_logo ? null : record?.matches ? 'verified' : record?.record ? 'failed' : 'pending'

  return (
    <Card className="mt-6 p-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <h3 className="text-sm font-semibold text-text">Sender logo (BIMI)</h3>
          <p className="mt-1 text-sm text-muted">
            Shows your logo next to mail from <span className="font-mono">@{domain.domain}</span> in inboxes that
            support BIMI. Gmail and Apple Mail require a VMC or CMC certificate; Yahoo shows logos without one.
          </p>
        </div>
        <div className="flex items-center gap-2">
          {data?.ready && <StatusPill status="verified" label="Ready" />}
          <Button variant="outline" onClick={load} disabled={loading}>
            <RefreshCw className={`h-4 w-4 ${loading ? 'animate-spin' : ''}`} /> Check
          </Button>
        </div>
      </div>

      {!data && loading && (
        <div className="mt-4 flex items-center gap-2 text-xs text-muted">
          <Spinner className="h-3.5 w-3.5" /> Checking DNS…
        </div>
      )}

      {data && (
        <ol className="mt-5 space-y-5">
          <Step done={dmarc.enforced} title="1. DMARC set to quarantine or reject">
            {dmarc.record ? (
              <p className="text-sm text-muted">
                Found at <span className="font-mono text-xs">{dmarc.host}</span>: policy{' '}
                <span className="font-mono text-xs">{dmarc.policy || 'missing'}</span>
                {dmarc.pct !== 100 && (
                  <>
                    , <span className="font-mono text-xs">pct={dmarc.pct}</span>
                  </>
                )}
                .
              </p>
            ) : (
              <p className="text-sm text-muted">No DMARC record found.</p>
            )}
            {!dmarc.enforced && (
              <>
                <p className="mt-2 text-sm text-muted">
                  BIMI needs an enforced policy at 100%. Once your mail passes DMARC reliably, update the TXT
                  record at <span className="font-mono text-xs">_dmarc.{domain.domain}</span>, keeping any{' '}
                  <span className="font-mono text-xs">rua</span> you already use:
                </p>
                <div className="mt-2 max-w-full">
                  <CopyableMono value="v=DMARC1; p=quarantine; pct=100;" />
                </div>
              </>
            )}
          </Step>

          <Step done={data.has_logo} title="2. Upload your logo">
            <p className="text-sm text-muted">
              Square SVG in the SVG Tiny PS profile (<span className="font-mono text-xs">baseProfile="tiny-ps"</span>),
              with a <span className="font-mono text-xs">&lt;title&gt;</span>, 32 KB max. We host it for you.
            </p>
            <div className="mt-3 flex flex-wrap items-center gap-3">
              {data.logo_url && (
                <img
                  src={data.logo_url}
                  alt="Sender logo"
                  className="h-14 w-14 rounded-full border border-border bg-white object-contain"
                />
              )}
              {canWrite && (
                <>
                  <input ref={fileRef} type="file" accept=".svg,image/svg+xml" className="hidden" onChange={upload} />
                  <Button variant="outline" onClick={() => fileRef.current?.click()} disabled={busy}>
                    <Upload className="h-4 w-4" /> {data.has_logo ? 'Replace' : 'Upload SVG'}
                  </Button>
                  {data.has_logo && (
                    <Button variant="outline" onClick={removeLogo} disabled={busy}>
                      <Trash2 className="h-4 w-4" /> Remove
                    </Button>
                  )}
                </>
              )}
            </div>
            {errors.length > 0 && (
              <ul className="mt-3 list-disc space-y-1 pl-5 text-sm text-danger">
                {errors.map((e) => (
                  <li key={e}>{e}</li>
                ))}
              </ul>
            )}
            {data.logo_url && !data.logo_url.startsWith('https://') && (
              <p className="mt-2 text-xs text-warning">The logo URL is not HTTPS, so inboxes will ignore it.</p>
            )}
          </Step>

          <Step done={recordState === 'verified'} title="3. Publish the BIMI record">
            {!data.suggested_record ? (
              <p className="text-sm text-muted">Upload a logo first to get your record.</p>
            ) : (
              <>
                <div className="mb-2 flex items-center gap-2">
                  <span className="text-sm text-muted">Add this TXT record at your DNS provider.</span>
                  <StatusPill
                    status={recordState}
                    label={recordState === 'verified' ? 'Found' : recordState === 'failed' ? 'Mismatch' : 'Not found'}
                  />
                </div>
                <div className="overflow-x-auto rounded-lg border border-border">
                  <table className="w-full min-w-[560px] text-sm">
                    <thead>
                      <tr className="border-b border-border bg-surface-2/60 text-left text-xs text-muted">
                        <th className="px-4 py-2.5 font-medium">Type</th>
                        <th className="px-4 py-2.5 font-medium">Name</th>
                        <th className="w-full px-4 py-2.5 font-medium">Value</th>
                        <th className="px-4 py-2.5 font-medium">TTL</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr>
                        <td className="px-4 py-2.5 font-mono text-xs text-text">TXT</td>
                        <td className="px-4 py-2.5">
                          <div className="max-w-56">
                            <CopyableMono value={data.suggested_record.name} truncate />
                          </div>
                        </td>
                        <td className="px-4 py-2.5">
                          <div className="max-w-64">
                            <CopyableMono value={data.suggested_record.value} truncate />
                          </div>
                        </td>
                        <td className="px-4 py-2.5 text-xs text-muted">Auto</td>
                      </tr>
                    </tbody>
                  </table>
                </div>
                {recordState === 'failed' && (
                  <p className="mt-2 text-sm text-muted">
                    A BIMI record exists but points to a different logo:{' '}
                    <span className="break-all font-mono text-xs">{record.logo_url || 'none'}</span>
                  </p>
                )}
              </>
            )}
          </Step>

          <Step optional title="4. Certificate (VMC or CMC)">
            <p className="text-sm text-muted">
              Needed for Gmail and Apple Mail. Buy it from a certificate authority such as DigiCert or Sectigo
              with this same logo, host the <span className="font-mono text-xs">.pem</span>, and paste its HTTPS
              URL here. It's added to the record above as <span className="font-mono text-xs">a=</span>.
            </p>
            <div className="mt-3 flex flex-col gap-2 sm:flex-row">
              <Input
                value={vmc}
                onChange={(e) => setVmc(e.target.value)}
                placeholder={`https://${domain.domain}/bimi/vmc.pem`}
                disabled={!canWrite || busy}
              />
              {canWrite && (
                <Button variant="outline" onClick={saveVmc} disabled={busy || vmc === (data.vmc_url || '')}>
                  Save
                </Button>
              )}
            </div>
            {vmcError && <p className="mt-2 text-sm text-danger">{vmcError}</p>}
          </Step>
        </ol>
      )}
    </Card>
  )
}

function Step({ done, optional, title, children }) {
  return (
    <li className="flex gap-3">
      <span className="mt-0.5 shrink-0">
        {optional ? (
          <span className="block h-4 w-4 rounded-full border border-border" />
        ) : done ? (
          <CircleCheck className="h-4 w-4 text-success" />
        ) : (
          <CircleX className="h-4 w-4 text-muted" />
        )}
      </span>
      <div className="min-w-0 flex-1">
        <p className="mb-1 text-sm font-medium text-text">
          {title}
          {optional && <span className="ml-1 font-normal text-muted">(optional)</span>}
        </p>
        {children}
      </div>
    </li>
  )
}
