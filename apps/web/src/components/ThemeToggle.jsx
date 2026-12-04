import { Monitor, Moon, Sun } from 'lucide-react'
import { motion } from 'framer-motion'
import { useTheme } from '../theme/ThemeContext'

// Three states, not two: Light -> Dark -> System. The system position is what
// makes the control reversible - with only two, the first click permanently
// opts you out of following the OS.
const NEXT_LABEL = {
  light: 'Switch to dark',
  dark: 'Follow your system',
  system: 'Switch to light',
}

export default function ThemeToggle() {
  const { theme, preference, cycle } = useTheme()

  // Which position the control is IN - not which theme is being rendered.
  const position = preference ?? 'system'

  const Icon = position === 'light' ? Moon : position === 'dark' ? Sun : Monitor

  return (
    <button
      onClick={cycle}
      title={NEXT_LABEL[position]}
      aria-label={NEXT_LABEL[position]}
      className="flex h-9 w-9 items-center justify-center rounded-lg border border-border text-muted hover:bg-surface hover:text-text"
    >
      <motion.span
        key={position}
        initial={{ rotate: -90, opacity: 0 }}
        animate={{ rotate: 0, opacity: 1 }}
      >
        <Icon className="h-4 w-4" />
      </motion.span>
    </button>
  )
}
