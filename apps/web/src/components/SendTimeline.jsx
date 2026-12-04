import { Ban, CheckCircle2, Clock, Eye, MousePointerClick, ShieldAlert, ShieldX } from 'lucide-react'
import { formatDateTime } from '../lib/dates'

// The SES timeline behind one message (GET /send-logs/{id} -> events) plus
// the engagement counters on the row itself. Rendered inside the send-log
// drawers; the superadmin drawer passes events=null and gets the counters only.
const META = {
  delivered: { Icon: CheckCircle2, cls: 'bg-success-soft text-success', label: 'Delivered' },
  delayed: { Icon: Clock, cls: 'bg-warning-soft text-warning', label: 'Delayed' },
  bounced: { Icon: ShieldX, cls: 'bg-danger-soft text-danger', label: 'Bounced' },
  complained: { Icon: ShieldAlert, cls: 'bg-danger-soft text-danger', label: 'Complained' },
  rejected: { Icon: Ban, cls: 'bg-danger-soft text-danger', label: 'Rejected by the mail provider' },
  opened: { Icon: Eye, cls: 'bg-accent-soft text-accent', label: 'Opened' },
  clicked: { Icon: MousePointerClick, cls: 'bg-accent-soft text-accent', label: 'Clicked' },
}

function describe(e) {
  const d = e.detail || {}
  const bot = d.bot ? ' · likely a bot' : ''
  switch (e.type) {
    case 'delayed':
      return [d.type || 'temporary failure', d.recipients?.[0]?.diagnostic_code].filter(Boolean).join(' · ')
    case 'bounced':
      return [d.type, d.sub_type, d.diagnostic_code].filter(Boolean).join(' · ')
    case 'complained':
      return d.feedback_type || ''
    case 'delivered':
      return d.smtp_response || ''
    case 'opened':
      return `${d.ip || ''}${bot}`.trim()
    case 'clicked':
      return `${d.link || ''}${bot}`.trim()
    case 'rejected':
      return d.reason || ''
    default:
      return ''
  }
}

export default function SendTimeline({ log, events }) {
  const opens = log.open_count ?? 0
  const clicks = log.click_count ?? 0

  return (
    <>
      {(opens > 0 || clicks > 0) && (
        <div>
          <div className="mb-1 text-xs text-muted">Engagement</div>
          <div className="text-text">
            {opens > 0 && (
              <span>
                Opened {opens}×
                {log.opened_at && <span className="text-muted"> · first {formatDateTime(log.opened_at)}</span>}
              </span>
            )}
            {opens > 0 && clicks > 0 && <span className="text-muted"> · </span>}
            {clicks > 0 && (
              <span>
                Clicked {clicks}×
                {log.clicked_at && <span className="text-muted"> · first {formatDateTime(log.clicked_at)}</span>}
              </span>
            )}
          </div>
        </div>
      )}
      {events?.length > 0 && (
        <div>
          <div className="mb-1 text-xs text-muted">Timeline</div>
          <ul className="space-y-2">
            {events.map((e, i) => {
              const { Icon, cls, label } = META[e.type] || META.delivered
              const text = describe(e)
              return (
                <li key={i} className="flex items-start gap-2">
                  <span className={`mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-md ${cls}`}>
                    <Icon className="h-3 w-3" />
                  </span>
                  <div className="min-w-0">
                    <div className="text-text">
                      {label} <span className="text-xs text-muted">{formatDateTime(e.occurred_at)}</span>
                    </div>
                    {text && <div className="truncate text-xs text-muted">{text}</div>}
                  </div>
                </li>
              )
            })}
          </ul>
        </div>
      )}
    </>
  )
}
