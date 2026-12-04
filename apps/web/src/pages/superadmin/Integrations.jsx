import { Suspense, useEffect, useState } from 'react'
import { AlertCircle, Archive, HardDrive, Settings2, Sparkles, Workflow } from 'lucide-react'
import api from '../../lib/api'
import { Button, Card, Field, Input, Modal, PageHeader, PasswordInput } from '../../components/ui'
import SkeletonGroup, { Skeleton } from '../../components/Skeleton'
import useSkeletonGate from '../../lib/useSkeletonGate'
import StatusPill from '../../components/StatusPill'
import CopyableMono from '../../components/CopyableMono'
import Toggle from '../../components/Toggle'
import { GithubIcon, GoogleIcon } from '../Login'
import { edition, withExtras } from '../../edition'

// Platform-level third-party config, one tile per integration: Google and
// GitHub sign-in, storage, automations and AI, plus the edition's own (Cloud:
// payments, the affiliate program and ad pixels).
// Each tile's Configure button opens its form in a modal. Credentials live in
// the settings table (secrets encrypted, write-only) so operators never need a
// redeploy to change them.
export default function Integrations() {
  const [configs, setConfigs] = useState(null)
  const [openKey, setOpenKey] = useState(null)
  const gate = useSkeletonGate(!!configs)

  useEffect(() => {
    api.get('/superadmin/integrations').then(({ data }) => setConfigs(data.data))
  }, [])

  const tiles = configs
    ? [
        {
          key: 'google',
          title: 'Google Sign-In',
          description: 'Let customers sign up and log in with their Google account.',
          icon: <GoogleIcon />,
          live: configs.google.enabled && configs.google.configured,
          Form: GoogleForm,
        },
        configs.github && {
          key: 'github',
          title: 'GitHub Sign-In',
          description: 'Let customers sign up and log in with their GitHub account.',
          icon: <GithubIcon className="h-5 w-5 text-text" />,
          live: configs.github.enabled && configs.github.configured,
          Form: GithubForm,
        },
        configs.s3 && {
          key: 's3',
          title: 'Amazon S3',
          description: 'Where received email is stored. Downloads are signed links straight from S3, never through our servers.',
          icon: <Archive className="h-5 w-5 text-muted" />,
          live: configs.s3.configured,
          Form: S3Form,
        },
        configs.r2 && {
          key: 'r2',
          title: 'Cloudflare R2',
          description: 'Optional. Received email is stored on S3 by default; connect R2 to store it there instead, with no egress fees.',
          icon: <HardDrive className="h-5 w-5 text-muted" />,
          live: configs.r2.enabled && configs.r2.configured,
          Form: R2Form,
        },
        configs.automations && {
          key: 'automations',
          title: 'Automation engine',
          description: 'Platform-wide pause for every customer automation. Events keep being logged while paused.',
          icon: <Workflow className="h-5 w-5 text-muted" />,
          live: !configs.automations.paused,
          Form: AutomationsForm,
        },
        configs.anthropic && {
          key: 'anthropic',
          title: 'Claude (AI)',
          description: 'Powers "Build with AI" in the automation editor. Every build is one paid Claude request.',
          icon: <Sparkles className="h-5 w-5 text-muted" />,
          live: configs.anthropic.enabled && configs.anthropic.configured,
          Form: AnthropicForm,
        },
      ].filter(Boolean)
    : []
  const allTiles = configs ? withExtras(tiles, edition.integrationTiles(configs).filter(Boolean)) : []

  const active = allTiles.find((t) => t.key === openKey)
  const close = () => setOpenKey(null)

  return (
    <div>
      <PageHeader
        title="Integrations"
        description="Changes apply immediately."
      />
      {gate.ready ? (
        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
          {allTiles.map((t) => (
            <IntegrationTile key={t.key} tile={t} onConfigure={() => setOpenKey(t.key)} />
          ))}
        </div>
      ) : (
        gate.showSkeleton && (
          <SkeletonGroup className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            {Array.from({ length: 6 }, (_, i) => (
              <Card key={i} className="p-5">
                <Skeleton className="h-10 w-10 rounded-lg" />
                <Skeleton className="mt-4 h-4 w-36" />
                <Skeleton className="mt-2 h-3 w-full" />
                <Skeleton className="mt-1.5 h-3 w-2/3" />
                <Skeleton className="mt-5 h-8 w-full rounded-lg" />
              </Card>
            ))}
          </SkeletonGroup>
        )
      )}

      <Modal
        open={!!active}
        onClose={close}
        size={active?.size}
        title={
          active && (
            <span className="flex items-center gap-3">
              <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-surface-2">
                {active.icon}
              </span>
              <span className="flex flex-wrap items-center gap-2">
                {active.title}
                {active.badge}
              </span>
            </span>
          )
        }
      >
        {/* Mounted per open, so every form starts from the saved config. */}
        {active && (
          <Suspense fallback={<Skeleton className="h-40 w-full" />}>
          <active.Form
            config={configs[active.key]}
            onSaved={(d) => {
              setConfigs(d)
              close()
            }}
            onCancel={close}
          />
          </Suspense>
        )}
      </Modal>
    </div>
  )
}

function IntegrationTile({ tile, onConfigure }) {
  return (
    <Card className="flex flex-col p-5">
      <div className="flex items-start justify-between gap-3">
        <div className="flex h-10 w-10 items-center justify-center rounded-lg bg-surface-2">
          {tile.icon}
        </div>
        <StatusPill status={tile.live ? 'enabled' : 'disabled'} />
      </div>
      <div className="mt-4 flex flex-wrap items-center gap-2 text-sm font-medium text-text">
        {tile.title}
        {tile.badge}
      </div>
      <p className="mt-1 line-clamp-2 flex-1 text-xs text-muted">{tile.description}</p>
      <Button variant="outline" size="sm" className="mt-5 w-full" onClick={onConfigure}>
        <Settings2 className="h-4 w-4" /> Configure
      </Button>
    </Card>
  )
}

function AutomationsForm({ config, onSaved, onCancel }) {
  const [running, setRunning] = useState(!config.paused)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  async function submit(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      const { data } = await api.patch('/superadmin/integrations/automations', { paused: !running })
      onSaved(data.data)
    } catch (err) {
      setError(err.response?.data?.message || 'Something went wrong. Try again.')
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit}>
      <div className="space-y-4">
        <ToggleRow
          title="Run automations"
          description="Off pauses every automation on the platform: nothing enrols, advances or wakes. Turning it back on resumes held runs straight away; delays that ended meanwhile continue within a minute."
          checked={running}
          onChange={setRunning}
        />
        {!running && !config.paused && (
          <p className="flex items-start gap-2 rounded-lg bg-warning-soft px-3 py-2 text-xs text-warning">
            <AlertCircle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
            Customers are not notified. Wait steps that receive their event while paused will not see it.
          </p>
        )}
      </div>

      <FormFooter error={error} busy={busy} onCancel={onCancel} />
    </form>
  )
}

// Copy for the social sign-in forms. Everything else about Google and GitHub
// is identical: client id, write-only secret, a redirect URI to paste back
// into the provider, and the enable toggle.
const SOCIAL_FORMS = {
  google: {
    name: 'Google',
    idHint: 'OAuth 2.0 client from Google Cloud Console.',
    idPlaceholder: '1234567890-abc.apps.googleusercontent.com',
    secretHint: 'From the same OAuth client in Google Cloud Console.',
    secretPlaceholder: 'GOCSPX-…',
    redirectLabel: 'Redirect URI',
    redirectHint: 'Add this as an authorized redirect URI on the OAuth client in Google Cloud Console.',
  },
  github: {
    name: 'GitHub',
    idHint: 'From an OAuth App: GitHub > Settings > Developer settings > OAuth Apps.',
    idPlaceholder: 'Ov23li…',
    secretHint: 'Generate one on the same OAuth App.',
    secretPlaceholder: '',
    redirectLabel: 'Authorization callback URL',
    redirectHint: 'Paste this as the "Authorization callback URL" on the OAuth App.',
  },
}

function GoogleForm(props) {
  return <SocialForm provider="google" {...props} />
}

function GithubForm(props) {
  return <SocialForm provider="github" {...props} />
}

function SocialForm({ provider, config, onSaved, onCancel }) {
  const copy = SOCIAL_FORMS[provider]
  const [clientId, setClientId] = useState(config.client_id || '')
  const [secret, setSecret] = useState('')
  const [enabled, setEnabled] = useState(config.enabled)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  async function submit(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      const payload = { enabled, client_id: clientId.trim() || null }
      // The secret is write-only: only send it when a new one was typed,
      // otherwise the saved one is kept.
      if (secret.trim()) payload.client_secret = secret.trim()
      const { data } = await api.patch(`/superadmin/integrations/${provider}`, payload)
      onSaved(data.data)
    } catch (err) {
      setError(err.response?.data?.message || 'Something went wrong. Try again.')
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit}>
      <div className="space-y-4">
        <Field label="Client ID" hint={copy.idHint}>
          <Input
            value={clientId}
            onChange={(e) => setClientId(e.target.value)}
            placeholder={copy.idPlaceholder}
            className="font-mono text-xs"
            maxLength={255}
          />
        </Field>

        <Field
          label="Client Secret"
          hint={config.has_secret ? 'A secret is saved. Leave blank to keep it.' : copy.secretHint}
        >
          <PasswordInput
            value={secret}
            onChange={(e) => setSecret(e.target.value)}
            placeholder={config.has_secret ? '••••••••••••••••' : copy.secretPlaceholder}
            autoComplete="off"
            maxLength={255}
          />
        </Field>

        <Field label={copy.redirectLabel} hint={copy.redirectHint}>
          <CopyableMono value={config.redirect_uri} />
        </Field>

        <ToggleRow
          title={`Enable ${copy.name} sign-in`}
          description={`Shows the ${copy.name} button on the login and register pages.`}
          checked={enabled}
          onChange={setEnabled}
        />
      </div>

      <FormFooter error={error} busy={busy} onCancel={onCancel} />
    </form>
  )
}

function AnthropicForm({ config, onSaved, onCancel }) {
  const [apiKey, setApiKey] = useState('')
  const [model, setModel] = useState(config.model || '')
  const [enabled, setEnabled] = useState(config.enabled)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  async function submit(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      const payload = { enabled, model: model.trim() || null }
      // Write-only: only send when a new key was typed.
      if (apiKey.trim()) payload.api_key = apiKey.trim()
      const { data } = await api.patch('/superadmin/integrations/anthropic', payload)
      onSaved(data.data)
    } catch (err) {
      setError(err.response?.data?.message || 'Something went wrong. Try again.')
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit}>
      <div className="space-y-4">
        <Field
          label="API key"
          hint={config.has_api_key ? 'A key is saved. Leave blank to keep it.' : 'From the Claude Console under API keys.'}
        >
          <PasswordInput
            value={apiKey}
            onChange={(e) => setApiKey(e.target.value)}
            placeholder={config.has_api_key ? '••••••••••••••••' : 'sk-ant-...'}
            autoComplete="off"
            maxLength={255}
          />
        </Field>
        <Field label="Model" hint="Leave blank for the default (claude-opus-5-5).">
          <Input value={model} onChange={(e) => setModel(e.target.value)} placeholder="claude-opus-5-5" className="font-mono text-xs" maxLength={100} />
        </Field>
        <ToggleRow
          title="Enable Build with AI"
          description="Shows the button in every customer's automation editor. Limited to 3 builds a minute and 20 an hour per account."
          checked={enabled}
          onChange={setEnabled}
        />
      </div>
      <FormFooter error={error} busy={busy} onCancel={onCancel} />
    </form>
  )
}

// Amazon S3: the bucket SES writes received email into, and where it is kept.
// The region is fixed (it is the inbound region, which also sets every
// domain's MX host). Keys are optional - blank uses the AWS keys SES sends
// with. Saving runs a live write check against the bucket.
function S3Form({ config, onSaved, onCancel }) {
  const [bucket, setBucket] = useState(config.bucket || '')
  const [topicArn, setTopicArn] = useState(config.topic_arn || '')
  const [accessKeyId, setAccessKeyId] = useState('')
  const [secret, setSecret] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  async function save(extra = {}) {
    setError('')
    setBusy(true)
    try {
      const payload = { bucket: bucket.trim() || null, topic_arn: topicArn.trim() || null, ...extra }
      // Keys are write-only: only send when a new value was typed.
      if (accessKeyId.trim()) payload.access_key_id = accessKeyId.trim()
      if (secret.trim()) payload.secret_access_key = secret.trim()
      const { data } = await api.patch('/superadmin/integrations/s3', payload)
      onSaved(data.data)
    } catch (err) {
      setError(err.response?.data?.message || 'Something went wrong. Try again.')
      setBusy(false)
    }
  }

  return (
    <form
      onSubmit={(e) => {
        e.preventDefault()
        save()
      }}
    >
      <div className="space-y-4">
        <Field label="Region" hint="The inbound region. The bucket and the SNS topic must be in it.">
          <CopyableMono value={config.region} />
        </Field>

        <Field label="Bucket" hint="A private bucket. Do not turn on public access - downloads use signed links.">
          <Input
            value={bucket}
            onChange={(e) => setBucket(e.target.value)}
            placeholder="sendscape-inbound"
            className="font-mono text-xs"
            maxLength={63}
          />
        </Field>

        <Field label="SNS topic ARN" hint="The topic the SES receipt rule notifies when mail arrives.">
          <Input
            value={topicArn}
            onChange={(e) => setTopicArn(e.target.value)}
            placeholder="arn:aws:sns:us-east-1:123456789012:sendscape-inbound"
            className="font-mono text-xs"
            maxLength={256}
          />
        </Field>

        <Field
          label="Access Key ID"
          hint={
            config.has_access_key_id
              ? 'A key is saved. Leave blank to keep it.'
              : 'Optional. Blank uses the AWS keys SES sends with. A dedicated IAM key needs s3:GetObject, PutObject, DeleteObject and ListBucket on this bucket.'
          }
        >
          <PasswordInput
            value={accessKeyId}
            onChange={(e) => setAccessKeyId(e.target.value)}
            placeholder={config.has_access_key_id ? '••••••••••••••••' : 'AKIA…'}
            autoComplete="off"
            maxLength={128}
          />
        </Field>

        <Field
          label="Secret Access Key"
          hint={config.has_secret_access_key ? 'A secret is saved. Leave blank to keep it.' : 'Needed only with a dedicated key.'}
        >
          <PasswordInput
            value={secret}
            onChange={(e) => setSecret(e.target.value)}
            placeholder={config.has_secret_access_key ? '••••••••••••••••' : 'wJalr…'}
            autoComplete="off"
            maxLength={256}
          />
        </Field>

        {config.has_own_keys && (
          <Button type="button" variant="ghost" size="sm" disabled={busy} onClick={() => save({ clear_keys: true })}>
            Use the SES keys instead
          </Button>
        )}
      </div>

      <FormFooter error={error} busy={busy} onCancel={onCancel} />
    </form>
  )
}

// Cloudflare R2: an optional alternative to S3 for storing received email.
// With R2 on, each message (the .eml plus every attachment) is stored on R2
// and every download is a presigned R2 link - the bytes never pass through
// our servers. Saving with it on runs a live write check against the bucket.
function R2Form({ config, onSaved, onCancel }) {
  const [accountId, setAccountId] = useState(config.account_id || '')
  const [bucket, setBucket] = useState(config.bucket || '')
  const [accessKeyId, setAccessKeyId] = useState('')
  const [secret, setSecret] = useState('')
  const [enabled, setEnabled] = useState(config.enabled)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  async function submit(e) {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      const payload = { enabled, account_id: accountId.trim() || null, bucket: bucket.trim() || null }
      // Keys are write-only: only send when a new value was typed.
      if (accessKeyId.trim()) payload.access_key_id = accessKeyId.trim()
      if (secret.trim()) payload.secret_access_key = secret.trim()
      const { data } = await api.patch('/superadmin/integrations/r2', payload)
      onSaved(data.data)
    } catch (err) {
      setError(err.response?.data?.message || 'Something went wrong. Try again.')
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit}>
      <div className="space-y-4">
        <Field label="Account ID" hint="Cloudflare dashboard > R2 > Overview (32 characters).">
          <Input
            value={accountId}
            onChange={(e) => setAccountId(e.target.value)}
            placeholder="0123456789abcdef0123456789abcdef"
            className="font-mono text-xs"
            maxLength={32}
          />
        </Field>

        <Field label="Bucket" hint="A private bucket. Do not turn on public access - downloads use signed links.">
          <Input
            value={bucket}
            onChange={(e) => setBucket(e.target.value)}
            placeholder="sendscape-inbound"
            className="font-mono text-xs"
            maxLength={63}
          />
        </Field>

        <Field
          label="Access Key ID"
          hint={
            config.has_access_key_id
              ? 'A key is saved. Leave blank to keep it.'
              : 'R2 > Manage R2 API tokens > Create token, with Object Read & Write on this bucket only.'
          }
        >
          <PasswordInput
            value={accessKeyId}
            onChange={(e) => setAccessKeyId(e.target.value)}
            placeholder={config.has_access_key_id ? '••••••••••••••••' : ''}
            autoComplete="off"
            maxLength={128}
          />
        </Field>

        <Field
          label="Secret Access Key"
          hint={config.has_secret_access_key ? 'A secret is saved. Leave blank to keep it.' : 'Shown once when the token is created.'}
        >
          <PasswordInput
            value={secret}
            onChange={(e) => setSecret(e.target.value)}
            placeholder={config.has_secret_access_key ? '••••••••••••••••' : ''}
            autoComplete="off"
            maxLength={256}
          />
        </Field>

        <ToggleRow
          title="Store received email on R2"
          description="New messages are stored on R2 instead of S3. Saving checks that we can write to the bucket."
          checked={enabled}
          onChange={setEnabled}
        />      </div>

      <FormFooter error={error} busy={busy} onCancel={onCancel} />
    </form>
  )
}

export function ToggleRow({ title, description, checked, onChange }) {
  return (
    <div className="flex items-center justify-between rounded-lg border border-border bg-surface-2/50 px-4 py-3">
      <div className="min-w-0 pr-4">
        <div className="text-sm font-medium text-text">{title}</div>
        <div className="text-xs text-muted">{description}</div>
      </div>
      <Toggle checked={checked} onChange={onChange} />
    </div>
  )
}

// Inline error on the left, Cancel + Save on the right. A successful save
// closes the modal; the tile's status pill shows the result.
export function FormFooter({ error, busy, onCancel }) {
  return (
    <div className="mt-5 flex items-center justify-between gap-4 border-t border-border pt-4">
      <div className="min-w-0 text-sm">
        {error && (
          <p className="flex items-center gap-1.5 text-danger">
            <AlertCircle className="h-4 w-4 shrink-0" />
            <span className="truncate">{error}</span>
          </p>
        )}
      </div>
      <div className="flex shrink-0 gap-2">
        <Button type="button" variant="ghost" onClick={onCancel}>
          Cancel
        </Button>
        <Button type="submit" disabled={busy}>
          {busy ? 'Saving…' : 'Save changes'}
        </Button>
      </div>
    </div>
  )
}
