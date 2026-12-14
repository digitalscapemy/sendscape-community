// One vocabulary for send-log status presentation, shared by the customer and
// superadmin recent-activity lists so an icon can never disagree with the pill.
import { AlertTriangle, Ban, CheckCircle2, Clock, Mail, Send, ShieldAlert, ShieldX } from 'lucide-react'
import { STYLES } from '../components/StatusPill'

const ICONS = {
  accepted: Send,
  delayed: Clock,
  delivered: CheckCircle2,
  bounced: ShieldX,
  complained: ShieldAlert,
  rejected: Ban,
  failed: AlertTriangle,
}

export function sendStatusMeta(status) {
  const s = STYLES[status]
  return {
    Icon: ICONS[status] || Mail,
    // bg-{tone}-soft text-{tone}: the chip takes the background, the lucide icon
    // inherits the text color through currentColor - no extra class needed.
    cls: s?.cls || 'bg-surface-2 text-muted',
    label: s?.label || status,
  }
}

const STALE_MS = 48 * 60 * 60 * 1000

// The Reason column: why a send is still in transit (the latest SES delay, or
// that no final result came in 48 hours), and for a final failure its cause.
export function sendReason(row) {
  if (!row) return ''
  if (row.status === 'accepted' || row.status === 'delayed') {
    if (row.status_reason) return row.status_reason
    const age = Date.now() - new Date(row.created_at).getTime()
    return age > STALE_MS ? 'No final result after 48 hours' : 'Waiting for the recipient server'
  }
  if (row.status === 'bounced') return row.bounce_sub_type || row.bounce_type || ''
  if (row.status === 'failed' || row.status === 'rejected') return row.error || ''
  return ''
}
