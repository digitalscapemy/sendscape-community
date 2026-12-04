import { Children, cloneElement, isValidElement, useId, useState } from 'react'
import { createPortal } from 'react-dom'
import { motion } from 'framer-motion'
import { Eye, EyeOff } from 'lucide-react'

// Small, token-driven primitives shared across the app. Every color here is a
// semantic token, so dark/light is automatic.

export function Button({ variant = 'primary', size = 'md', className = '', ...props }) {
  const base =
    'inline-flex items-center justify-center gap-2 rounded-lg font-medium transition-colors disabled:opacity-50 disabled:pointer-events-none focus:outline-none focus-visible:ring-2 focus-visible:ring-accent/50'
  const sizes = { sm: 'h-8 px-3 text-sm', md: 'h-10 px-4 text-sm', lg: 'h-11 px-5 text-base' }
  const variants = {
    primary: 'bg-accent text-accent-fg hover:opacity-90',
    secondary: 'bg-surface-2 text-text hover:bg-border',
    outline: 'border border-border text-text hover:bg-surface',
    ghost: 'text-muted hover:text-text hover:bg-surface',
    danger: 'bg-danger text-white hover:opacity-90',
  }
  return <button className={`${base} ${sizes[size]} ${variants[variant]} ${className}`} {...props} />
}

export function Card({ className = '', children, ...props }) {
  return (
    <div
      className={`rounded-2xl border border-border-glass bg-surface-glass ${className}`}
      {...props}
    >
      {children}
    </div>
  )
}

// size="sm" (h-8) matches the height of filter pills and tab buttons. It has to
// be a prop: h-10 lives in the same class list and would win over a passed-in
// h-8 whatever the caller does.
export function Input({ className = '', size = 'md', ...props }) {
  const height = size === 'sm' ? 'h-8' : 'h-10'
  return (
    <input
      className={`${height} w-full rounded-lg border border-border bg-bg px-3 text-sm text-text placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-accent/40 focus:shadow-glow-sm disabled:cursor-not-allowed disabled:bg-surface-2 disabled:text-muted ${className}`}
      {...props}
    />
  )
}

// Masked field with a reveal toggle. Wraps Input so it keeps the same border,
// focus ring and disabled treatment; the button sits in the gutter carved out
// by pr-10.
export function PasswordInput({ className = '', ...props }) {
  const [visible, setVisible] = useState(false)
  const Icon = visible ? EyeOff : Eye
  const label = visible ? 'Hide password' : 'Show password'
  return (
    <div className="relative">
      <Input type={visible ? 'text' : 'password'} className={`pr-10 ${className}`} {...props} />
      <button
        type="button"
        onClick={() => setVisible((v) => !v)}
        aria-label={label}
        aria-pressed={visible}
        title={label}
        className="absolute inset-y-0 right-0 flex w-10 items-center justify-center rounded-r-lg text-muted transition-colors hover:text-text focus:outline-none focus-visible:ring-2 focus-visible:ring-accent/50"
      >
        <Icon className="h-4 w-4" aria-hidden="true" />
      </button>
    </div>
  )
}

// Checkbox with its label as one click target. accent-accent tints the native
// control from the theme token, so it tracks light/dark without a custom SVG.
export function Checkbox({ label, className = '', ...props }) {
  return (
    <label className={`flex cursor-pointer items-start gap-2.5 text-sm text-muted ${className}`}>
      <input
        type="checkbox"
        className="mt-0.5 h-4 w-4 shrink-0 cursor-pointer rounded border-border bg-surface-2 accent-accent"
        {...props}
      />
      <span className="min-w-0">{label}</span>
    </label>
  )
}

// Native <select>, styled to match Input. The popup itself is drawn by the OS
// and ignores our theme - that is a known trade-off, taken over hand-rolling a
// listbox for what are short, boring option lists.
export function Select({ className = '', children, ...props }) {
  return (
    <select
      className={`h-10 w-full rounded-lg border border-border bg-bg px-3 text-sm text-text focus:border-accent focus:outline-none focus:ring-2 focus:ring-accent/40 ${className}`}
      {...props}
    >
      {children}
    </select>
  )
}

export function Label({ className = '', ...props }) {
  return <label className={`mb-1.5 block text-sm font-medium text-text ${className}`} {...props} />
}

// A single control child gets an id so the visible label names it (the
// placeholder is not an accessible name). A child with its own id keeps it.
export function Field({ label, hint, children }) {
  const autoId = useId()
  const only = Children.count(children) === 1 && isValidElement(children) ? children : null
  const id = only ? only.props.id ?? autoId : undefined
  return (
    <div>
      {label && <Label htmlFor={id}>{label}</Label>}
      {only && only.props.id == null ? cloneElement(only, { id }) : children}
      {hint && <p className="mt-1 text-xs text-muted">{hint}</p>}
    </div>
  )
}

export function Spinner({ className = '' }) {
  return (
    <div
      className={`h-5 w-5 animate-spin rounded-full border-2 border-border border-t-accent ${className}`}
    />
  )
}

export function EmptyState({ icon: Icon, title, description, action, className = 'py-16' }) {
  return (
    <div className={`flex flex-col items-center justify-center rounded-xl border border-dashed border-border text-center ${className}`}>
      {Icon && <Icon className="mb-3 h-8 w-8 text-muted" />}
      <h3 className="text-sm font-semibold text-text">{title}</h3>
      {description && <p className="mt-1 max-w-sm text-sm text-muted">{description}</p>}
      {action && <div className="mt-4">{action}</div>}
    </div>
  )
}

export function PageHeader({ title, description, action }) {
  return (
    <div className="mb-6 flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between sm:gap-4">
      <div className="min-w-0">
        <h1 className="truncate text-xl font-semibold text-text">{title}</h1>
        {description && <p className="mt-1 text-sm text-muted">{description}</p>}
      </div>
      {action && <div className="shrink-0">{action}</div>}
    </div>
  )
}

// size 'md' = forms/confirms; 'lg' = longer forms; 'xl' = wide dialogs (plans).
// lg and xl scroll internally so tall content never pushes the dialog off small viewports.
export function Modal({ open, onClose, title, children, size = 'md' }) {
  if (!open) return null
  const width = {
    md: 'max-w-md',
    lg: 'max-w-xl max-h-[90vh] overflow-y-auto',
    wide: 'max-w-[620px] max-h-[90vh] overflow-y-auto',
    xl: 'max-w-4xl max-h-[90vh] overflow-y-auto',
    '2xl': 'max-w-[1200px] max-h-[90vh] overflow-y-auto',
  }[size]
  // Portal to <body>: a fixed overlay inside the page tree inherits ancestor
  // interference - an ancestor's transform or filter becomes its containing block, and
  // spacing utilities like space-y-* stamp sibling margins onto it. On the
  // body it always spans the real viewport, wherever the Modal is rendered.
  return createPortal(
    <div className="fixed inset-0 z-50 m-0 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-black/40" onClick={onClose} />
      <motion.div
        initial={{ opacity: 0, scale: 0.97, y: 8 }}
        animate={{ opacity: 1, scale: 1, y: 0 }}
        className={`relative z-10 w-full ${width} rounded-xl border border-border bg-surface p-5 shadow-xl`}
      >
        {title && <h2 className="mb-4 text-base font-semibold text-text">{title}</h2>}
        {children}
      </motion.div>
    </div>,
    document.body
  )
}
