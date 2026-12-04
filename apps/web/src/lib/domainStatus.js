// One vocabulary for domain setup status, shared by the Domains list and the
// detail page so they can never disagree.

// SES MailFromDomainStatus -> StatusPill key.
export const MAIL_FROM_PILL = { success: 'verified', temporary_failure: 'pending' }

export function mailFromPill(domain) {
  return MAIL_FROM_PILL[domain.mail_from_status] || domain.mail_from_status || 'pending'
}

// Unverified domains are removed automatically on `auto_delete_at` (backend
// config/domains.php). Null once verified. `soon` matches the backend's
// 3-day warning email.
export function autoDeleteInfo(domain, now = Date.now()) {
  if (!domain?.auto_delete_at || domain.verification_status === 'verified') return null
  const at = new Date(domain.auto_delete_at)
  if (Number.isNaN(at.getTime())) return null
  const days = Math.max(0, Math.ceil((at.getTime() - now) / 86_400_000))
  return { at: domain.auto_delete_at, days, soon: days <= 3 }
}

export function autoDeleteLabel(info) {
  if (!info) return ''
  if (info.days === 0) return 'Removing today'
  return `Removed in ${info.days} ${info.days === 1 ? 'day' : 'days'}`
}

// A domain reads Verified only when every required section is done: DKIM
// verification AND the sender-branding MAIL FROM records (DMARC excluded as
// optional). Sending is still gated on DKIM alone.
export function overallDomainPill(domain) {
  // Another Sendscape account verified this domain first - it can never
  // verify here, so it must not read as "waiting for DNS".
  if (domain.claimed) return 'claimed'
  // Taken out of SES while the account was suspended; the next check
  // reconnects it with new DKIM records.
  if (domain.released_at) return 'released'
  if (domain.verification_status === 'verified' && domain.mail_from_status === 'success') {
    return 'verified'
  }
  return domain.verification_status === 'failed' ? 'failed' : 'pending'
}
