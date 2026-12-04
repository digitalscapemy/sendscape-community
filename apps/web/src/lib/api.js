import axios from 'axios'

// Single axios instance. The dashboard authenticates with a Sanctum token sent
// as a Bearer header. "Remember me" keeps it in localStorage (survives closing
// the browser); without it the token lives in sessionStorage and dies with the
// tab, and the server expires it after 12 hours anyway.
const api = axios.create({
  baseURL: '/api',
  headers: { Accept: 'application/json' },
})

export function setAuthToken(token, remember = true) {
  try {
    localStorage.removeItem('token')
    sessionStorage.removeItem('token')
    if (token) (remember ? localStorage : sessionStorage).setItem('token', token)
  } catch {
    // Storage blocked: the header below still works until the tab closes.
  }
  if (token) {
    api.defaults.headers.common.Authorization = `Bearer ${token}`
  } else {
    delete api.defaults.headers.common.Authorization
  }
}

/** The stored token, remembered or not. Null in Node (prerender). */
export function storedToken() {
  try {
    if (typeof localStorage === 'undefined') return null
    return localStorage.getItem('token') ?? sessionStorage.getItem('token')
  } catch {
    return null
  }
}

/**
 * Which account subsequent requests act on.
 *
 * Carries an account ID. Null means "my own account". Membership is verified
 * server-side on every request, so a forged value buys nothing.
 *
 * Remembered in sessionStorage - per tab, so two tabs can sit on two accounts
 * without silently showing each other's data, and a reload stays put.
 */
const ACCOUNT_KEY = 'account'

export function setAccountHeader(id) {
  if (id) {
    api.defaults.headers.common['X-Sendscape-Account'] = String(id)
  } else {
    delete api.defaults.headers.common['X-Sendscape-Account']
  }
  try {
    if (id) sessionStorage.setItem(ACCOUNT_KEY, String(id))
    else sessionStorage.removeItem(ACCOUNT_KEY)
  } catch {
    // Storage blocked: the selection just won't survive a reload.
  }
}

export function storedAccount() {
  try {
    return typeof sessionStorage === 'undefined' ? null : sessionStorage.getItem(ACCOUNT_KEY)
  } catch {
    return null
  }
}

// Restore token on load. storedToken() is guarded because
// scripts/prerender.mjs imports the app in Node, where there is no storage.
const existing = storedToken()
if (existing) {
  api.defaults.headers.common.Authorization = `Bearer ${existing}`
}

// A dead token used to produce silent 401s on every request, leaving the
// dashboard half-rendered with no explanation. Bounce to the sign-in page
// instead - and never on the auth calls themselves, where a wrong password is
// a 401/422 the form has to render rather than a redirect.
api.interceptors.response.use(null, (err) => {
  const url = err.config?.url ?? ''

  // A seat that was revoked while the tab was open. Drop back to the personal
  // account rather than leaving the page wedged on a 403.
  if (err.response?.status === 403 && err.response?.data?.error === 'account_forbidden') {
    setAccountHeader(null)
    if (typeof window !== 'undefined') window.location.assign('/user')
    return Promise.reject(err)
  }

  // Suspended by an operator: the account is in limited mode - signed in,
  // but only Account health and Appeals answer. Anything else lands there
  // (where the reason and the appeal button are) instead of a wedged 403.
  if (err.response?.status === 403 && err.response?.data?.error === 'account_suspended') {
    setAccountHeader(null)
    if (typeof window !== 'undefined' && !/^\/user\/(health|appeals)(\/|$)/.test(window.location.pathname)) {
      window.location.assign('/user/health')
    }
    return Promise.reject(err)
  }

  if (err.response?.status === 401 && !url.startsWith('/auth/')) {
    setAuthToken(null)
    if (typeof window !== 'undefined' && !window.location.pathname.startsWith('/login')) {
      window.location.assign('/login')
    }
  }
  return Promise.reject(err)
})

export default api
