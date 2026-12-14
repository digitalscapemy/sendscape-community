import { useEffect, useState } from 'react'
import { useNavigate, Link } from 'react-router-dom'
import { dash } from '../lib/paths'
import {
  Globe,
  Inbox,
  Info,
  Plus,
  Sparkle,
  X,
} from 'lucide-react'
import { useAuth } from '../auth/AuthContext'
import api from '../lib/api'
import { Button, Card, Checkbox, EmptyState, Input, Label, Modal, PageHeader } from '../components/ui'
import RegionSelect from '../components/RegionSelect'
import StatusPill from '../components/StatusPill'
import BrandBadge from '../components/BrandBadge'
import { autoDeleteInfo, autoDeleteLabel, overallDomainPill } from '../lib/domainStatus'
import { formatDate } from '../lib/dates'
import SkeletonGroup, { SkeletonList, SkeletonPageHeader } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import LoadError from '../components/LoadError'

const DEFAULT_SETTINGS = {
  region: '',
  return_path: 'send',
  tracking_subdomain: '',
  track_clicks: true,
  track_opens: false,
}

// One row of the advanced options card: label on the left, the control on
// the right. Stacks on narrow screens.
function OptionRow({ label, badge, children }) {
  return (
    <div className="grid grid-cols-1 gap-3 py-4 sm:grid-cols-[12rem_minmax(0,1fr)] sm:items-start sm:gap-6">
      <div className="flex items-center gap-3 sm:min-h-10">
        <p className="text-sm text-text">{label}</p>
        {badge}
      </div>
      <div className="min-w-0">{children}</div>
    </div>
  )
}

function AdvancedOptions({ regions, recommended, settings, set }) {
  return (
    <div className="divide-y divide-border px-5">
      <OptionRow
        label="Region"
        badge={
          recommended &&
          settings.region === recommended && (
            <span className="-ml-1 inline-flex items-center gap-1 rounded-full bg-accent px-2 py-0.5 text-[11px] font-medium text-accent-fg">
              <Sparkle className="h-3 w-3" aria-hidden="true" /> Recommended
            </span>
          )
        }
      >
        {regions ? (
          <RegionSelect regions={regions} value={settings.region} onChange={(v) => set('region', v)} />
        ) : (
          <div className="h-10 animate-pulse rounded-lg bg-surface-2" />
        )}
      </OptionRow>

      <OptionRow label="Custom return-path">
        <Input
          value={settings.return_path}
          onChange={(e) => set('return_path', e.target.value)}
          placeholder="send"
          maxLength={63}
        />
      </OptionRow>

      <OptionRow label="Tracking subdomain">
        <Input
          value={settings.tracking_subdomain}
          onChange={(e) => set('tracking_subdomain', e.target.value)}
          placeholder="links"
          maxLength={63}
        />
      </OptionRow>

      <OptionRow label="Tracking options">
        <div className="space-y-3 sm:pt-2">
          <Checkbox
            label={<span className="text-text">Enable click tracking</span>}
            checked={settings.track_clicks}
            onChange={(e) => set('track_clicks', e.target.checked)}
          />
          <Checkbox
            label={
              <span className="inline-flex items-center gap-1.5 text-text">
                Enable open tracking
                <span title="Open tracking can produce inaccurate results - mail apps that preload images count as opens.">
                  <Info className="h-4 w-4 text-muted" aria-label="About open tracking" />
                </span>
              </span>
            }
            checked={settings.track_opens}
            onChange={(e) => set('track_opens', e.target.checked)}
          />
        </div>
      </OptionRow>
    </div>
  )
}

export default function Domains() {
  const { account } = useAuth()
  const [domains, setDomains] = useState(null)
  const [open, setOpen] = useState(false)
  const [name, setName] = useState('')
  const [settings, setSettings] = useState(DEFAULT_SETTINGS)
  const [regions, setRegions] = useState(null)
  const [recommended, setRecommended] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  // Required per domain: the sending rules are agreed every time a domain is
  // added, and the backend records the version, time and IP of each tick.
  const [acceptPolicy, setAcceptPolicy] = useState(false)
  const [loadError, setLoadError] = useState(null)
  const navigate = useNavigate()
  const { ready, showSkeleton } = useSkeletonGate(!!domains)

  function load() {
    setLoadError(null)
    api
      .get('/domains')
      .then((r) => setDomains(r.data.data))
      .catch(setLoadError)
  }
  useEffect(load, [])

  // Fetched once, the first time the dialog opens. The server picks the
  // default from the account's country, so the closest region is preselected.
  function openAdd() {
    setError('')
    setOpen(true)
    if (regions) return
    api
      .get('/domains/regions')
      .then((r) => {
        setRegions(r.data.data)
        setRecommended(r.data.recommended || '')
        setSettings((s) => ({ ...s, region: s.region || r.data.recommended }))
      })
      .catch(() => setRegions([]))
  }

  function set(key, value) {
    setSettings((s) => ({ ...s, [key]: value }))
  }

  async function add(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      const { data } = await api.post('/domains', {
        domain: name.trim(),
        region: settings.region || undefined,
        return_path: settings.return_path.trim() || undefined,
        tracking_subdomain: settings.tracking_subdomain.trim() || null,
        track_clicks: settings.track_clicks,
        track_opens: settings.track_opens,
        accept_policy: acceptPolicy,
      })
      setOpen(false)
      setName('')
      setAcceptPolicy(false)
      setSettings((s) => ({ ...DEFAULT_SETTINGS, region: s.region }))
      navigate(dash(account, `/domains/${data.data.id}`))
    } catch (err) {
      const errors = err.response?.data?.errors
      const first = errors && Object.values(errors)[0]?.[0]
      setError(first || err.response?.data?.message || 'Could not add domain.')
    } finally {
      setBusy(false)
    }
  }

  // Only a failed FIRST load replaces the page; a failed refresh keeps the list.
  if (loadError && !domains) return <LoadError error={loadError} onRetry={load} />

  if (!ready) {
    return !showSkeleton ? null : (
      <SkeletonGroup>
        <SkeletonPageHeader action />
        <SkeletonList rows={4} />
      </SkeletonGroup>
    )
  }

  return (
    <div>
      <PageHeader
        title="Domains"
        description={
          account?.domain_limit
            ? `Verify a domain to start sending from it · ${domains.length} of ${account.domain_limit} used`
            : 'Verify a domain to start sending from it'
        }
        action={
          <Button onClick={openAdd}>
            <Plus className="h-4 w-4" /> Add domain
          </Button>
        }
      />

      {domains.length === 0 ? (
        <EmptyState
          icon={Globe}
          title="No domains yet"
          description="Add your first sending domain. We'll give you DNS records to verify you own it."
          action={
            <Button onClick={openAdd}>
              <Plus className="h-4 w-4" /> Add domain
            </Button>
          }
        />
      ) : (
        <Card className="overflow-hidden">
          <ul className="divide-y divide-border">
            {domains.map((d) => (
              <li
                key={d.id}
                onClick={() => navigate(dash(account, `/domains/${d.id}`))}
                className="flex cursor-pointer items-center justify-between px-5 py-4 hover:bg-surface-2"
              >
                <div className="flex min-w-0 items-center gap-3">
                  <Globe className="h-4 w-4 shrink-0 text-muted" />
                  <span className="truncate font-mono text-sm text-text">{d.domain}</span>
                </div>
                <div className="flex shrink-0 items-center gap-2">
                  {/* Receiving is per domain - show where each one stands. */}
                  {d.inbound?.enabled && (
                    <span
                      className={`inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-xs font-medium ${
                        d.inbound.status === 'verified' ? 'bg-accent-soft text-accent' : 'bg-warning-soft text-warning'
                      }`}
                    >
                      <Inbox className="h-3 w-3" />
                      <span className="hidden sm:inline">
                        {d.inbound.status === 'verified' ? 'Receiving' : 'MX pending'}
                      </span>
                    </span>
                  )}
                  {autoDeleteInfo(d) && (
                    <span
                      title={`Removed automatically on ${formatDate(d.auto_delete_at)} unless verified`}
                      className={`hidden text-xs sm:inline ${autoDeleteInfo(d).soon ? 'text-warning' : 'text-muted'}`}
                    >
                      {autoDeleteLabel(autoDeleteInfo(d))}
                    </span>
                  )}
                  <BrandBadge domain={d} />
                  <StatusPill status={overallDomainPill(d)} />
                </div>
              </li>
            ))}
          </ul>
        </Card>
      )}

      <Modal open={open} onClose={() => setOpen(false)} size="wide">
        <div className="mb-6 flex items-start gap-4 sm:gap-5">
          <div className="min-w-0 flex-1 self-center">
            <h2 className="text-xl font-semibold text-text">Add a domain</h2>
          </div>
          <button
            type="button"
            onClick={() => setOpen(false)}
            aria-label="Close"
            className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-border text-muted transition-colors hover:bg-surface-2 hover:text-text focus:outline-none focus-visible:ring-2 focus-visible:ring-accent/50"
          >
            <X className="h-4 w-4" />
          </button>
        </div>

        {error && <div className="mb-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{error}</div>}

        <form onSubmit={add}>
          <div>
            <Label htmlFor="add-domain-name" className="text-base">
              Domain <span className="text-danger">*</span>
            </Label>
            <div className="relative">
              <Globe
                className="pointer-events-none absolute left-3.5 top-1/2 h-5 w-5 -translate-y-1/2 text-muted"
                aria-hidden="true"
              />
              <Input
                id="add-domain-name"
                value={name}
                onChange={(e) => setName(e.target.value)}
                placeholder="yourbrand.com or updates.yourbrand.com"
                className="h-12 pl-11 text-base"
                required
                autoFocus
              />
            </div>
          </div>

          <div className="mt-6 overflow-hidden rounded-xl border border-border">
            <h3 className="border-b border-border bg-surface-2/40 px-5 py-3.5 text-sm font-medium text-text">
              Advanced options
            </h3>
            <AdvancedOptions regions={regions} recommended={recommended} settings={settings} set={set} />
          </div>

          <div className="mt-6 rounded-xl border border-border bg-surface-2/40 px-4 py-3.5">
            <Checkbox
              checked={acceptPolicy}
              onChange={(e) => setAcceptPolicy(e.target.checked)}
              required
              label={
                <>
                  I agree to the{' '}
                  <Link to="/policies/acceptable-use" target="_blank" className="text-accent hover:underline">
                    Acceptable Use Policy
                  </Link>
                  ,{' '}
                  <Link to="/policies/sending-health" target="_blank" className="text-accent hover:underline">
                    Sending Rules
                  </Link>{' '}
                  and{' '}
                  <Link to="/policies/enforcement" target="_blank" className="text-accent hover:underline">
                    Enforcement Policy
                  </Link>
                  . I will only email people who opted in, never use purchased or scraped lists, and keep my
                  bounce rate under 4% and spam complaints under 0.08%. I understand that breaking these rules
                  pauses or suspends sending on my account.
                </>
              }
            />
          </div>

          <div className="-mx-5 mt-6 flex justify-end gap-3 border-t border-border px-5 pt-5">
            <Button type="button" variant="outline" size="lg" onClick={() => setOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" size="lg" disabled={busy || !acceptPolicy}>
              <Plus className="h-4 w-4" /> {busy ? 'Adding…' : 'Add domain'}
            </Button>
          </div>
        </form>
      </Modal>
    </div>
  )
}
