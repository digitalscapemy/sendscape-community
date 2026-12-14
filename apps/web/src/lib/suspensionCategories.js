// Mirrors backend App\Support\SuspensionCategories. The category drives what
// the customer is told (explanation, fix steps, policy link) and whether the
// account's domains are blocklisted when their SES identities are released
// (phishing, spam and fraud are abuse; the rest are not).
export const SUSPENSION_CATEGORIES = [
  { value: 'phishing', label: 'Phishing / brand impersonation', abuse: true },
  { value: 'spam', label: 'Spam / unsolicited email', abuse: true },
  { value: 'fraud', label: 'Fraud / scam', abuse: true },
  { value: 'aup_violation', label: 'Other Acceptable Use violation', abuse: false },
  // Set automatically on the 4th reputation pause in 30 days (AutoResume).
  { value: 'reputation', label: 'Repeated bounce/complaint pauses', abuse: false },
  { value: 'other', label: 'Other', abuse: false },
]

export function suspensionCategoryLabel(value) {
  if (!value || value === 'manual') return 'Not recorded'
  return SUSPENSION_CATEGORIES.find((c) => c.value === value)?.label ?? value
}
