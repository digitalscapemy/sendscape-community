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
