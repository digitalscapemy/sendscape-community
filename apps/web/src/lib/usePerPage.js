import { useState } from 'react'

// Matches Concerns\PerPage::PER_PAGE_OPTIONS on the backend; the API refuses
// anything else.
export const PER_PAGE_OPTIONS = [25, 50, 100]

// The "Rows per page" choice for one list, remembered per browser under its
// own key. Storage may be blocked (private windows, previews), in which case
// the choice simply lasts until reload.
export default function usePerPage(key, fallback = 25) {
  const storageKey = `perPage.${key}`
  const [perPage, setState] = useState(() => {
    try {
      const n = Number(localStorage.getItem(storageKey))
      return PER_PAGE_OPTIONS.includes(n) ? n : fallback
    } catch {
      return fallback
    }
  })

  function setPerPage(n) {
    setState(n)
    try {
      localStorage.setItem(storageKey, String(n))
    } catch {
      // Storage blocked: keep the in-memory choice.
    }
  }

  return [perPage, setPerPage]
}
