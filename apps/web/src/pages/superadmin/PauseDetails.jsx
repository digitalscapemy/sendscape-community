import { Link } from 'react-router-dom'
import { formatDateTime } from '../../lib/dates'

// Operator-only explanation of WHY an account is paused: which rail fired,
// when, and the evidence it recorded (users.paused_source / paused_details).

export const PAUSE_SOURCES = {
  abuse: 'Anti-phishing (automatic)',
  reputation: 'Reputation kill switch (automatic)',
  ses_tenant: 'AWS paused the tenant (automatic)',
  manual: 'Paused by an operator',
  account_deleted: 'Account deleted',
  // suspension categories (lib/suspensionCategories.js)
  phishing: 'Suspended: phishing / brand impersonation',
  spam: 'Suspended: spam',
  fraud: 'Suspended: fraud / scam',
  aup_violation: 'Suspended: Acceptable Use violation',
  other: 'Suspended: other',
}

const KINDS = {
  brand_impersonation: 'Brand impersonation',
  phishing_content: 'Phishing content',
}

const FIELDS = {
  domain: 'Sending domain',
  from_name: 'Sender name',
  local_part: 'Sender address',
  link: 'Link in the message',
}

const RULES = {
  lifetime_bounce_rate: 'Hard-bounce rate over the pause limit on 1,000+ sends (since the last lift)',
  lifetime_complaint_rate: 'Complaint rate over the pause limit on 1,000+ sends (since the last lift)',
  window_bounce_rate: 'Hard-bounce rate over the pause limit on 1,000+ sends in the last 24 hours',
  window_complaint_rate: 'Complaint rate over the pause limit on 1,000+ sends in the last 24 hours',
  lifetime_bounce_rate_review: 'Hard-bounce rate over the published limit (since the last lift)',
  lifetime_complaint_rate_severe: 'Complaint rate 1%+ on 5+ complaints (since the last lift)',
  window_complaint_rate_severe: 'Complaint rate 1%+ on 5+ complaints in the last 24 hours',
  lifetime_complaint_rate_review: 'Complaint rate over the published limit (since the last lift)',
  window_bounce_rate_review: 'Hard-bounce rate over the published limit in the last 24 hours',
  window_complaint_rate_review: 'Complaint rate over the published limit in the last 24 hours',
  complaint_after_flag: 'A complaint arrived on mail the phishing check had flagged',
  ses_sending_paused: 'SES returned SendingPausedException for this tenant',
}

/** Short one-line label for lists. */
export function pauseSummary(u) {
  if (!u?.is_paused) return null
  const d = u.paused_details || {}
  if (u.paused_source === 'abuse') {
    if (d.kind === 'brand_impersonation') return `Imitates ${d.brand ?? 'a brand'}${d.value ? ` (${d.value})` : ''}`
    if (d.kind === 'phishing_content') return `Phishing: ${d.reasons?.[0] ?? 'content'}`
  }
  return u.paused_reason || PAUSE_SOURCES[u.paused_source] || 'Paused'
}

function Row({ label, children }) {
  if (children === null || children === undefined || children === '') return null
  return (
    <div className="grid grid-cols-[8.5rem_1fr] gap-2 text-sm">
      <dt className="text-danger/70">{label}</dt>
      <dd className="min-w-0 break-words text-danger/90">{children}</dd>
    </div>
  )
}

export default function PauseDetails({ user }) {
  const d = user.paused_details || {}
  const source = user.paused_source

  return (
    <dl className="mt-3 space-y-1.5">
      <Row label="Paused by">{PAUSE_SOURCES[source] ?? (source ? source : 'Unknown (paused before reasons were recorded)')}</Row>
      <Row label="When">{user.paused_at ? formatDateTime(user.paused_at) : null}</Row>

      {source === 'abuse' && (
        <>
          <Row label="Check">{KINDS[d.kind] ?? d.kind}</Row>
          <Row label="Brand">{typeof d.brand === 'string' ? d.brand : null}</Row>
          <Row label="Matched in">{d.field ? `${FIELDS[d.field] ?? d.field}: "${d.value}"` : null}</Row>
          <Row label="Matched token">{d.token}</Row>
          <Row label="Score">{d.score ?? null}</Row>
          {Array.isArray(d.reasons) && d.reasons.length > 0 && (
            <Row label="Scanner reasons">
              <ul className="list-disc pl-4">{d.reasons.map((r, i) => <li key={i}>{r}</li>)}</ul>
            </Row>
          )}
          {d.brand && typeof d.brand === 'object' && (
            <Row label="Brand in content">{`${d.brand.brand} (${FIELDS[d.brand.field] ?? d.brand.field}: "${d.brand.value}")`}</Row>
          )}
          <Row label="From">{d.from}</Row>
          <Row label="Subject">{d.subject}</Row>
          <Row label="Channel">{d.channel ?? d.context}</Row>
        </>
      )}

      {source === 'reputation' && (
        <>
          <Row label="Rule">{RULES[d.rule] ?? d.rule}</Row>
          <Row label="Rate">{d.rate !== undefined ? `${d.rate}% (limit ${d.limit}%)` : null}</Row>
          <Row label="Counts">
            {d.sent !== undefined
              ? [`${d.sent} sent`, d.bounces !== undefined && `${d.bounces} hard bounces`, d.complaints !== undefined && `${d.complaints} complaints`].filter(Boolean).join(' · ')
              : null}
          </Row>
          <Row label="Complained send">{d.complained_send_log_id ? `#${d.complained_send_log_id}` : null}</Row>
        </>
      )}

      {source === 'ses_tenant' && (
        <>
          <Row label="Rule">{RULES[d.rule] ?? d.rule}</Row>
          <Row label="Tenant">{d.tenant}</Row>
          <Row label="Domain">{d.domain}</Row>
          <Row label="From">{d.from}</Row>
          <Row label="AWS message">{d.aws_message}</Row>
        </>
      )}

      {source === 'manual' && <Row label="Operator">{d.by_email}</Row>}

      {source === 'abuse' && (
        <p className="pt-1 text-xs text-danger/70">
          Full evidence is also in <Link to="/superadmin/anti-phishing" className="underline">Anti-phishing</Link>.
        </p>
      )}
    </dl>
  )
}
