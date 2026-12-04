// Remembers, per domain and per browser, that the customer just ran Domain
// Connect - so the detail page can say "your provider added the records, we're
// confirming them" instead of looking untouched while SES catches up. A viewer
// convenience only: storage can be missing or throw, and the page must still
// render correctly without it.

const TTL_MS = 24 * 60 * 60 * 1000
const key = (id) => `sendscape:dc-applied:${id}`

export function markDcApplied(id) {
  try {
    localStorage.setItem(key(id), String(Date.now()))
  } catch {
    // storage unavailable - the progress card just won't survive a reload
  }
}

export function isDcApplied(id) {
  try {
    const at = Number(localStorage.getItem(key(id)))
    if (!at) return false
    if (Date.now() - at > TTL_MS) {
      localStorage.removeItem(key(id))
      return false
    }
    return true
  } catch {
    return false
  }
}

export function clearDcApplied(id) {
  try {
    localStorage.removeItem(key(id))
  } catch {
    // nothing to clear
  }
}
