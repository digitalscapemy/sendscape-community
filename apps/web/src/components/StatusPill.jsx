import { motion } from 'framer-motion'

// Status legibility is the product. One pill, consistent semantics everywhere.
export const STYLES = {
  // domain / verification
  verified: { label: 'Verified', cls: 'bg-success-soft text-success' },
  pending: { label: 'Pending', cls: 'bg-warning-soft text-warning' },
  failed: { label: 'Failed', cls: 'bg-danger-soft text-danger' },
  // another account verified this domain first (one domain, one account)
  claimed: { label: 'In use', cls: 'bg-danger-soft text-danger' },
  // disconnected from SES while the account was suspended
  released: { label: 'Disconnected', cls: 'bg-warning-soft text-warning' },
  // send log
  // queued = accepted by us, waiting a moment for room at the mail
  // provider; sent automatically, never needs a retry.
  queued: { label: 'Queued', cls: 'bg-accent-soft text-accent' },
  // sending = a queued send handed to the mail provider this second.
  sending: { label: 'Sending', cls: 'bg-accent-soft text-accent' },
  accepted: { label: 'Accepted', cls: 'bg-accent-soft text-accent' },
  // delayed = SES is retrying after a temporary refusal (mailbox full,
  // greylisting); still in transit, settles to delivered or bounced.
  delayed: { label: 'Delayed', cls: 'bg-warning-soft text-warning' },
  delivered: { label: 'Delivered', cls: 'bg-success-soft text-success' },
  bounced: { label: 'Bounced', cls: 'bg-danger-soft text-danger' },
  complained: { label: 'Complained', cls: 'bg-danger-soft text-danger' },
  // rejected = refused by our rails (quota/suppression/paused/unverified);
  // 'failed' above (danger) doubles as the SES-error send status.
  rejected: { label: 'Rejected', cls: 'bg-warning-soft text-warning' },
  // received mail: dropped = refused by the domain's own rules (address not
  // accepted, over quota, virus) - kept as a row so the customer can see it.
  received: { label: 'Received', cls: 'bg-success-soft text-success' },
  dropped: { label: 'Dropped', cls: 'bg-warning-soft text-warning' },
  // account
  active: { label: 'Active', cls: 'bg-success-soft text-success' },
  paused: { label: 'Paused', cls: 'bg-danger-soft text-danger' },
  // integrations
  enabled: { label: 'Enabled', cls: 'bg-success-soft text-success' },
  disabled: { label: 'Disabled', cls: 'bg-surface-2 text-muted' },
  // affiliate - referral lifecycle
  converted: { label: 'Converted', cls: 'bg-success-soft text-success' },
  expired: { label: 'Expired', cls: 'bg-surface-2 text-muted' },
  void: { label: 'Void', cls: 'bg-danger-soft text-danger' },
  // affiliate - commission lifecycle ('pending' above covers the hold period)
  approved: { label: 'Cleared', cls: 'bg-accent-soft text-accent' },
  reversed: { label: 'Reversed', cls: 'bg-danger-soft text-danger' },
  // affiliate - payout lifecycle. 'declined', not 'rejected': that key is
  // already taken above by a WARNING-toned send status, and a declined payout
  // deserves danger weight.
  requested: { label: 'Requested', cls: 'bg-warning-soft text-warning' },
  paid: { label: 'Paid', cls: 'bg-success-soft text-success' },
  // A refunded payment is a terminal, notable state - not a failure. The
  // money arrived and then went back, which is worth seeing in a list.
  refunded: { label: 'Refunded', cls: 'bg-warning-soft text-warning' },
  declined: { label: 'Declined', cls: 'bg-danger-soft text-danger' },
  suspended: { label: 'Suspended', cls: 'bg-danger-soft text-danger' },
  closed: { label: 'Closed', cls: 'bg-surface-2 text-muted' },
  // superadmin email templates - an operator override is in effect
  customized: { label: 'Customized', cls: 'bg-accent-soft text-accent' },
  // account health (lib/policies.js HEALTH_PILL)
  healthy: { label: 'Healthy', cls: 'bg-success-soft text-success' },
  health_warning: { label: 'Warning', cls: 'bg-warning-soft text-warning' },
  at_risk: { label: 'At risk', cls: 'bg-danger-soft text-danger' },
  // over the published limit: sending continues while Trust & Safety decides
  under_review: { label: 'Under review', cls: 'bg-warning-soft text-warning' },
  // appeals (lib/policies.js APPEAL_PILL) - own keys, because 'approved' and
  // 'rejected' above already mean something else (affiliate / send status).
  appeal_pending: { label: 'Under review', cls: 'bg-warning-soft text-warning' },
  needs_info: { label: 'Needs your reply', cls: 'bg-accent-soft text-accent' },
  appeal_approved: { label: 'Approved', cls: 'bg-success-soft text-success' },
  appeal_rejected: { label: 'Not approved', cls: 'bg-danger-soft text-danger' },
  withdrawn: { label: 'Withdrawn', cls: 'bg-surface-2 text-muted' },
  lifted: { label: 'Lifted', cls: 'bg-surface-2 text-muted' },
  // brand verification - on a domain (brand_*) and an application (ba_*).
  // Own keys: 'pending' / 'approved' / 'rejected' already mean other things.
  brand_required: { label: 'Brand verification required', cls: 'bg-warning-soft text-warning' },
  brand_pending: { label: 'Brand review pending', cls: 'bg-accent-soft text-accent' },
  brand_needs_info: { label: 'Brand: needs your reply', cls: 'bg-accent-soft text-accent' },
  brand_authorized: { label: 'Brand authorized', cls: 'bg-success-soft text-success' },
  brand_rejected: { label: 'Brand not approved', cls: 'bg-danger-soft text-danger' },
  ba_pending: { label: 'Under review', cls: 'bg-warning-soft text-warning' },
  ba_needs_info: { label: 'Needs your reply', cls: 'bg-accent-soft text-accent' },
  ba_approved: { label: 'Approved', cls: 'bg-success-soft text-success' },
  ba_rejected: { label: 'Not approved', cls: 'bg-danger-soft text-danger' },
  ba_revoked: { label: 'Revoked', cls: 'bg-danger-soft text-danger' },
  ba_expired: { label: 'Expired', cls: 'bg-surface-2 text-muted' },
  ba_withdrawn: { label: 'Withdrawn', cls: 'bg-surface-2 text-muted' },
  // superadmin > Policies
  announced: { label: 'Sent', cls: 'bg-success-soft text-success' },
  not_announced: { label: 'Not sent', cls: 'bg-surface-2 text-muted' },
}

export default function StatusPill({ status, label }) {
  const s = STYLES[status] || { label: label || status, cls: 'bg-surface-2 text-muted' }
  return (
    <motion.span
      key={status}
      initial={{ opacity: 0.6 }}
      animate={{ opacity: 1 }}
      className={`inline-flex items-center rounded-full px-2.5 py-1 text-xs font-medium ${s.cls}`}
    >
      {label || s.label}
    </motion.span>
  )
}
