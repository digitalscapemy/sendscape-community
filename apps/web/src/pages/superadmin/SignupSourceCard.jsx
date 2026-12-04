import { Card } from '../../components/ui'
import StatusPill from '../../components/StatusPill'
import { formatDateTimeShort } from '../../lib/dates'
import { PAID_CHANNELS, platformLabel, sourceLabel } from '../../lib/signupSource'

// Where this account came from: the classified channel + platform and the two
// touches it was derived from (first visit, last sourced visit before signup).
export default function SignupSourceCard({ user }) {
  const attr = user.signup_attribution || {}
  const paid = PAID_CHANNELS.includes(user.signup_channel)

  return (
    <Card className="p-5">
      <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
        <h3 className="text-sm font-medium text-text">Signup source</h3>
        <StatusPill status={paid ? 'pending' : 'enabled'} label={paid ? 'Ads' : user.signup_channel ? 'Organic' : 'Unknown'} />
      </div>
      <p className="text-base font-semibold text-text">{sourceLabel(user.signup_channel, user.signup_platform)}</p>
      {!user.signup_channel && (
        <p className="mt-1 text-xs text-muted">This account signed up before source tracking was added.</p>
      )}

      {(attr.last || attr.first) && (
        <div className="mt-4 grid gap-3 sm:grid-cols-2">
          {attr.first && <Touch title="First visit" touch={attr.first} />}
          {attr.last && <Touch title="Last visit before signup" touch={attr.last} />}
        </div>
      )}
    </Card>
  )
}

function Touch({ title, touch }) {
  const rows = [
    ['From', touch.referrer && (platformLabel(touch.referrer) || touch.referrer)],
    ['Landed on', touch.landing],
    ['utm_source', touch.source],
    ['utm_medium', touch.medium],
    ['utm_campaign', touch.campaign],
    ['utm_content', touch.content],
    ['utm_term', touch.term],
    ['Ad click', touch.click && Object.keys(touch.click).join(', ')],
  ].filter(([, v]) => v)

  return (
    <div className="min-w-0 rounded-lg border border-border bg-surface-2/50 p-3">
      <div className="text-xs font-medium text-text">{title}</div>
      {touch.at && <div className="text-xs text-muted">{formatDateTimeShort(touch.at)}</div>}
      <dl className="mt-2 space-y-1 text-xs">
        {rows.length ? (
          rows.map(([k, v]) => (
            <div key={k} className="flex gap-2">
              <dt className="w-24 shrink-0 text-muted">{k}</dt>
              <dd className="min-w-0 break-all font-mono text-text">{v}</dd>
            </div>
          ))
        ) : (
          <div className="text-muted">Typed the address or a bookmark (no referrer).</div>
        )}
      </dl>
    </div>
  )
}
