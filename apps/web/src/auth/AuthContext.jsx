import { createContext, useContext, useEffect, useRef, useState } from 'react'
import api, { setAuthToken, setAccountHeader, storedAccount, storedToken } from '../lib/api'
import { setDateConfig } from '../lib/dates'
import { clearOverviewCache } from '../lib/useOverview'
import { clearDomainsCache } from '../lib/useDomains'
import { edition } from '../edition'

const AuthContext = createContext(null)

// Two distinct things, deliberately not merged:
//
//   user    - the PERSON. Name, email, credentials, display preferences.
//   account - the account being acted on. Plan, limits, pause state, and the
//             role this person holds on it.
//
// For a solo user they describe the same underlying row, but keeping them
// apart is what stops a member switched into someone else's account seeing
// their own quota under that account's name.
export function AuthProvider({ children }) {
  const [user, setUserState] = useState(null)
  const [account, setAccount] = useState(null)
  const [accounts, setAccounts] = useState([])
  const [pendingInvitations, setPendingInvitations] = useState([])
  const [loading, setLoading] = useState(true)
  // "Remember me" from the password step, held across a 2FA challenge.
  const rememberRef = useRef(true)

  // The single writer of the date-formatting config. A wrapper rather than an
  // effect, so the config updates in the SAME tick as the state and before any
  // consumer re-renders - otherwise the first paint after login formats in the
  // browser's zone and then silently corrects itself.
  function setUser(next) {
    setDateConfig(next)
    setUserState(next)
  }

  // Everything /auth/me returns, in one place.
  function adoptMe(payload) {
    setUser(payload.data)
    setAccount(payload.account ?? null)
    setAccounts(payload.accounts ?? [])
    setPendingInvitations(payload.pending_invitations ?? [])
  }

  async function refreshMe() {
    const { data } = await api.get('/auth/me')
    adoptMe(data)
    return data
  }

  // On boot, if we have a token, fetch the current user. The account header is
  // restored from this tab's stored selection first, so the very first request
  // already asks for the right account rather than the personal one.
  useEffect(() => {
    const token = storedToken()
    if (!token) {
      setLoading(false)
      return
    }

    setAccountHeader(storedAccount())

    // Only a 401 means the token is dead. A 5xx or a dropped connection - a
    // backend restarting mid-deploy - used to sign everyone out too; retry
    // those a few times and keep the token, so the next load just works.
    let cancelled = false
    async function boot(attempt = 0) {
      try {
        const r = await api.get('/auth/me')
        if (!cancelled) adoptMe(r.data)
      } catch (err) {
        if (cancelled) return
        const status = err.response?.status
        if (status === 401) {
          setAuthToken(null)
        } else if ((!status || status >= 500) && attempt < 3) {
          await new Promise((resolve) => setTimeout(resolve, 1000 * 2 ** attempt))
          return boot(attempt + 1)
        }
      }
      if (!cancelled) setLoading(false)
    }
    boot()

    return () => {
      cancelled = true
    }
  }, [])

  // Returns the raw payload, not a user: a 2FA account gets a challenge and no
  // token, and the caller has to be able to tell the two apart. Nothing is
  // stored until an actual token arrives.
  //
  // `remember` decides where the token is kept (see setAuthToken) and how long
  // the server lets it live. A 2FA challenge carries it server-side; the
  // client remembers it too, for adoptSession().
  async function login(email, password, remember = false) {
    const { data } = await api.post('/auth/login', { email, password, remember })

    if (data.two_factor) {
      rememberRef.current = remember
      return data
    }

    setAuthToken(data.token, remember)
    setAccountHeader(null)
    setUser(data.user)
    await refreshMe()
    return data
  }

  // Called once a 2FA challenge has been exchanged for a real token.
  async function adoptSession(data) {
    setAuthToken(data.token, rememberRef.current)
    setAccountHeader(null)
    setUser(data.user)
    await refreshMe()
    return data.user
  }

  // One object rather than positional arguments: the list had reached five and
  // the anti-spam token made six, at which point a caller silently swapping two
  // strings is a matter of time.
  async function register({ name, email, password, newsletter = false, acceptTerms = false, turnstileToken }) {
    const { data } = await api.post('/auth/register', {
      name,
      email,
      password,
      newsletter,
      accept_terms: acceptTerms,
      // Only sent when the widget produced one; the backend requires it only
      // when Turnstile is configured.
      turnstile_token: turnstileToken || undefined,
      // Edition extras (Cloud: referral, promo and ad attribution).
      ...edition.signupFields(),
      // Locked as the daily-quota zone (midnight here = daily reset). An id
      // the server does not know is ignored, and the dashboard asks instead.
      timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || undefined,
    })
    setAuthToken(data.token)
    setAccountHeader(null)
    setUser(data.user)
    await refreshMe()
    return data.user
  }

  // Used by the Google OAuth callback page once it has a token in the URL.
  async function adoptToken(token) {
    setAuthToken(token)
    setAccountHeader(null)
    const data = await refreshMe()
    return data.data
  }

  /**
   * Act as a different account.
   *
   * The selection is per tab (sessionStorage), so two browser tabs can sit on
   * two accounts without silently showing each other's data. The module caches
   * have to go with it, or the first paint after a switch shows the previous
   * account's quota and domains. Null (or your own id) = your own account.
   */
  async function switchAccount(id) {
    setAccountHeader(id)
    clearOverviewCache()
    clearDomainsCache()
    await refreshMe()
  }

  async function logout() {
    try {
      await api.post('/auth/logout')
    } catch (e) {
      // ignore
    }
    setAuthToken(null)
    setAccountHeader(null)
    setUser(null)
    setAccount(null)
    setAccounts([])
    setPendingInvitations([])
    clearOverviewCache()
    clearDomainsCache()
  }

  // Role checks read the abilities the SERVER resolved, so the role matrix
  // lives in exactly one place.
  const can = (ability) => account?.abilities?.includes(ability) ?? false

  return (
    <AuthContext.Provider
      value={{
        user,
        account,
        accounts,
        pendingInvitations,
        setUser,
        loading,
        can,
        login,
        register,
        adoptToken,
        adoptSession,
        switchAccount,
        refreshMe,
        logout,
      }}
    >
      {children}
    </AuthContext.Provider>
  )
}

export function useAuth() {
  const ctx = useContext(AuthContext)
  if (!ctx) throw new Error('useAuth must be used within AuthProvider')
  return ctx
}
