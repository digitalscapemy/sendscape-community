import { useEffect, useRef } from 'react'

// Cloudflare Turnstile, rendered explicitly rather than by auto-scanning the
// DOM so React owns the element's lifetime.
//
// The script and the widget's iframe both need CSP room - script-src and
// frame-src for challenges.cloudflare.com in frontend/nginx.conf. Without those
// the widget fails SILENTLY (no token, no visible error), which looks exactly
// like a user who did not solve it.
const SCRIPT_SRC = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit'

// One load per page, shared by every mount.
let scriptPromise = null

function loadScript() {
  if (scriptPromise) return scriptPromise

  scriptPromise = new Promise((resolve, reject) => {
    if (window.turnstile) {
      resolve()
      return
    }

    const script = document.createElement('script')
    script.src = SCRIPT_SRC
    script.async = true
    script.defer = true
    script.onload = () => resolve()
    script.onerror = () => {
      // Let a later mount retry - a blocked or flaky load should not be
      // permanent for the life of the tab.
      scriptPromise = null
      reject(new Error('Turnstile failed to load'))
    }
    document.head.appendChild(script)
  })

  return scriptPromise
}

/**
 * @param siteKey     public key from GET /auth/config; null means the check is
 *                    off and this renders nothing at all.
 * @param onToken     called with the token, or '' when it expires or errors.
 * @param resetSignal change this to reset the widget. Tokens are SINGLE USE, so
 *                    a submit that comes back 422 has already spent its token
 *                    and must get a fresh one before the user can retry.
 */
export default function Turnstile({ siteKey, onToken, onError, resetSignal = 0 }) {
  const holder = useRef(null)
  const widgetId = useRef(null)

  // Held in refs so a new inline callback on the parent's next render does not
  // tear down and re-render the widget (which would drop a solved token).
  const onTokenRef = useRef(onToken)
  const onErrorRef = useRef(onError)
  onTokenRef.current = onToken
  onErrorRef.current = onError

  useEffect(() => {
    if (!siteKey) return

    let cancelled = false

    loadScript()
      .then(() => {
        if (cancelled || !holder.current || !window.turnstile) return

        widgetId.current = window.turnstile.render(holder.current, {
          sitekey: siteKey,
          theme: 'auto',
          callback: (token) => onTokenRef.current?.(token),
          'expired-callback': () => onTokenRef.current?.(''),
          'error-callback': () => {
            onTokenRef.current?.('')
            onErrorRef.current?.()
          },
        })
      })
      .catch(() => onErrorRef.current?.())

    return () => {
      cancelled = true

      if (widgetId.current !== null && window.turnstile) {
        window.turnstile.remove(widgetId.current)
        widgetId.current = null
      }
    }
  }, [siteKey])

  useEffect(() => {
    if (!resetSignal || widgetId.current === null || !window.turnstile) return

    window.turnstile.reset(widgetId.current)
    onTokenRef.current?.('')
  }, [resetSignal])

  if (!siteKey) return null

  return <div ref={holder} className="flex justify-center" />
}
