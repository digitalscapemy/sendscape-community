// Dashboard URLs.
//
// The customer dashboard lives at /user. Which ACCOUNT is being acted on is
// not in the URL: AuthContext keeps the selected account id per tab and sends
// it as the X-Sendscape-Account header.
//
// That is not an IDOR: the server re-checks membership on EVERY request in
// ResolveAccount, so a forged id produces a 403, never someone else's data.
// The client chooses; the server decides. Do not move that check to the client.
//
// Old /user/{username}/* and /admin/* links redirect here (see App.jsx).

export const DASHBOARD_BASE = '/user'

/**
 * The dashboard root. Takes the account for call-site compatibility; every
 * account shares the same base now.
 */
export function dashboardBase() {
  return DASHBOARD_BASE
}

/**
 * Build a dashboard path: dash(account, '/domains') -> '/user/domains'.
 * `sub` is the part after the base and must start with '/' (or be empty).
 */
export function dash(_account, sub = '') {
  return `${DASHBOARD_BASE}${sub}`
}
