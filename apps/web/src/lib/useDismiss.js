import { useEffect, useRef } from 'react'

// Close-on-outside-click + Escape for popovers. Returns the ref to put on the
// wrapper element; the trigger must live inside it so clicking the trigger
// again toggles rather than instantly reopening.
export default function useDismiss(open, onClose) {
  const ref = useRef(null)

  useEffect(() => {
    if (!open) return
    function onMouseDown(e) {
      if (ref.current && !ref.current.contains(e.target)) onClose()
    }
    function onKeyDown(e) {
      if (e.key === 'Escape') onClose()
    }
    document.addEventListener('mousedown', onMouseDown)
    document.addEventListener('keydown', onKeyDown)
    return () => {
      document.removeEventListener('mousedown', onMouseDown)
      document.removeEventListener('keydown', onKeyDown)
    }
  }, [open, onClose])

  return ref
}
