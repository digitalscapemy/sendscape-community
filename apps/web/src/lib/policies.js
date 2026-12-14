import { useEffect, useState } from 'react'
import api from './api'

// The sending rules, as the review and pause rules enforce them.
//
// These defaults are what the prerender bakes into the static policy pages.
// On mount the pages correct themselves from GET /api/policies, which reads
// the same constants SuppressionService pauses with - so the published
// numbers can never drift from enforcement for longer than a page load.
// limit = over it the account goes under review (sending continues);
// pause_limit = the automatic pause, only on pause_min_volume sends or more.
export const DEFAULT_THRESHOLDS = {
  bounce_rate: { limit: 0.04, warn_at: 0.02, pause_limit: 0.05, pause_min_volume: 30, pause_min_count: 10, severe_limit: 0.1, severe_min_count: 20 },
  complaint_rate: { limit: 0.0008, warn_at: 0.0004, pause_limit: 0.001, severe_limit: 0.01, severe_min_count: 5 },
  pause_min_volume: 1000,
  window_hours: 24,
  window_min_volume: 30,
  window_min_bounces: 3,
  lifetime_min_volume: 50,
  min_complaints_to_pause: 2,
  warning_factor: 0.5,
  flag_lookback_days: 7,
}

export const DEFAULT_APPEALS = {
  cooldown_days: 7,
  max_per_restriction: 3,
  target_response_business_days: 2,
}

export const POLICY_LINKS = {
  terms: { name: 'Terms of Service', path: '/terms' },
  aup: { name: 'Acceptable Use Policy', path: '/policies/acceptable-use' },
  sending: { name: 'Sending Rules & Health Metrics', path: '/policies/sending-health' },
  enforcement: { name: 'Enforcement & Appeals Policy', path: '/policies/enforcement' },
}

// Effective date of the current texts (config/policies.php on the backend).
export const POLICY_EFFECTIVE = '7 December 2026'
// Sending Rules + Enforcement were revised for domain disable and the
// customer's own limits (config/policies.php 'sending' / 'enforcement').
export const SENDING_POLICY_EFFECTIVE = '7 December 2026'
// Enforcement gained automatic resume, probation after every resume and
// suspension on the 4th pause (config/policies.php 'enforcement').
export const ENFORCEMENT_POLICY_EFFECTIVE = '8 December 2026'

// Public API flood caps, per account (backend AppServiceProvider: the
// 'send', 'send-batch' and 'emails-read' limiters). Keep in step with it.
export const API_RATE_LIMITS = { send: 600, batch: 20, read: 300 }

/** "5%", "0.1%", "0.05%" - no trailing zeros. */
export function pct(fraction, digits = 2) {
  if (fraction === null || fraction === undefined || Number.isNaN(fraction)) return '-'
  return `${Number((fraction * 100).toFixed(digits))}%`
}

/** Live thresholds + appeal rules, falling back to the baked-in defaults. */
export function usePolicyConfig() {
  const [state, setState] = useState({ thresholds: DEFAULT_THRESHOLDS, appeals: DEFAULT_APPEALS, policies: null })

  useEffect(() => {
    let alive = true
    api
      .get('/policies')
      .then(({ data }) => {
        if (!alive) return
        setState({
          thresholds: { ...DEFAULT_THRESHOLDS, ...(data.thresholds || {}) },
          appeals: { ...DEFAULT_APPEALS, ...(data.appeals || {}) },
          policies: data.policies || null,
        })
      })
      .catch(() => {})
    return () => {
      alive = false
    }
  }, [])

  return state
}

// Health / appeal status -> StatusPill key.
export const HEALTH_PILL = {
  healthy: 'healthy',
  warning: 'health_warning',
  at_risk: 'at_risk',
  review: 'under_review',
  under_review: 'under_review',
  paused: 'paused',
  suspended: 'suspended',
}

export const APPEAL_PILL = {
  pending: 'appeal_pending',
  needs_info: 'needs_info',
  approved: 'appeal_approved',
  rejected: 'appeal_rejected',
  withdrawn: 'withdrawn',
}

export const RESTRICTION_SOURCE = {
  reputation: 'Bounce / complaint rate',
  abuse: 'Content or identity check',
  ses_tenant: 'Infrastructure provider',
  manual: 'Trust & Safety review',
  // suspension categories (App\Support\SuspensionCategories)
  phishing: 'Phishing',
  spam: 'Spam',
  fraud: 'Fraud',
  aup_violation: 'Acceptable Use violation',
  other: 'Trust & Safety review',
}
