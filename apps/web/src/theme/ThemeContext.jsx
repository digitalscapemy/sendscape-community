import { createContext, useCallback, useContext, useEffect, useState } from 'react'

const ThemeContext = createContext(null)

// Two separate ideas, deliberately not one:
//
//   preference — what the user CHOSE: 'light', 'dark', or null for "follow the
//                system". Null is the absence of a stored value, which is the
//                same contract public/theme-init.js already reads before paint.
//   theme      — what is actually rendered right now, i.e. the preference with
//                null resolved against the OS.
//
// Collapsing them is what broke this before: the provider persisted the
// RESOLVED theme on mount, so a first visit immediately stamped localStorage,
// the "follow system" listener (which checks for the absence of that key)
// stopped firing, and a user who touched the toggle once could never get back
// to system. Only an explicit choice writes storage now.

function systemTheme() {
  if (typeof window === 'undefined') return 'light'
  return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'
}

function storedPreference() {
  // Runs during render, so it also runs under the build-time prerender in Node.
  if (typeof window === 'undefined') return null
  try {
    const stored = localStorage.getItem('theme')
    return stored === 'dark' || stored === 'light' ? stored : null
  } catch {
    // Private mode and blocked site data both throw here. Following the system
    // is the right answer when we cannot remember anything.
    return null
  }
}

export function ThemeProvider({ children }) {
  const [preference, setPreference] = useState(storedPreference)
  const [system, setSystem] = useState(systemTheme)

  const theme = preference ?? system

  useEffect(() => {
    document.documentElement.setAttribute('data-theme', theme)
  }, [theme])

  // Persist only a real choice. Clearing the key is what "System" means, and
  // is what theme-init.js reads on the next load.
  useEffect(() => {
    try {
      if (preference) localStorage.setItem('theme', preference)
      else localStorage.removeItem('theme')
    } catch {
      // Storage unavailable: the choice still applies for this session.
    }
  }, [preference])

  // Track the OS so "System" is live, not just a value read once at boot.
  useEffect(() => {
    const mq = window.matchMedia('(prefers-color-scheme: dark)')
    const handler = (e) => setSystem(e.matches ? 'dark' : 'light')
    mq.addEventListener('change', handler)
    return () => mq.removeEventListener('change', handler)
  }, [])

  // Light -> Dark -> System -> Light. Cycling through System is the only way
  // back to it once a choice has been made.
  const cycle = useCallback(() => {
    setPreference((p) => (p === 'light' ? 'dark' : p === 'dark' ? null : 'light'))
  }, [])

  // Kept for callers that just want the other one of the two.
  const toggle = useCallback(() => {
    setPreference(() => (theme === 'dark' ? 'light' : 'dark'))
  }, [theme])

  return (
    <ThemeContext.Provider value={{ theme, preference, setPreference, cycle, toggle }}>
      {children}
    </ThemeContext.Provider>
  )
}

export function useTheme() {
  const ctx = useContext(ThemeContext)
  if (!ctx) throw new Error('useTheme must be used within ThemeProvider')
  return ctx
}
