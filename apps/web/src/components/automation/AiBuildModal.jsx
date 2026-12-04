import { useState } from 'react'
import { Sparkles } from 'lucide-react'
import api from '../../lib/api'
import { Button, Field, Modal, Spinner } from '../ui'

const EXAMPLES = [
  'When someone signs up, send a welcome email, wait 2 days, then send tips for getting started.',
  'When a checkout starts, wait up to 3 hours for an order to complete. If it does not, send a reminder email.',
  'When a trial starts, wait 11 days. If the contact is not on a paid plan, send a "your trial ends soon" email.',
]

/**
 * "Build with AI": describe the flow, get a draft graph back. The draft is
 * handed to onDraft and shown as an unsaved change - nothing is saved here.
 */
export default function AiBuildModal({ open, onClose, current, onDraft }) {
  const [prompt, setPrompt] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const replacing = (current?.steps?.length || 0) > 1

  async function build() {
    setBusy(true)
    setError('')
    try {
      const { data } = await api.post('/automations/ai-draft', { prompt, current: replacing ? current : null })
      onDraft(data.data)
      setPrompt('')
    } catch (err) {
      const status = err.response?.status
      setError(
        status === 429
          ? 'Too many AI requests. Wait a minute and try again.'
          : err.response?.data?.message || 'The AI could not build that. Try again.',
      )
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal open={open} onClose={busy ? () => {} : onClose} title="Build with AI" size="lg">
      <div className="space-y-4">
        <Field
          label="Describe the automation"
          hint={replacing ? 'The AI edits what is on the canvas now. Review the result, then Save.' : 'You review the result on the canvas before saving.'}
        >
          <textarea
            value={prompt}
            onChange={(e) => setPrompt(e.target.value)}
            maxLength={2000}
            rows={5}
            autoFocus
            placeholder="When someone signs up, send a welcome email, then follow up two days later..."
            className="w-full resize-y rounded-lg border border-border bg-bg p-3 text-sm text-text focus:outline-none focus:ring-2 focus:ring-accent/40"
          />
        </Field>
        {!prompt && (
          <div className="space-y-1.5">
            <div className="text-[11px] font-medium uppercase tracking-wide text-muted">Examples</div>
            {EXAMPLES.map((ex) => (
              <button
                key={ex}
                type="button"
                onClick={() => setPrompt(ex)}
                className="block w-full rounded-lg border border-border px-3 py-2 text-left text-xs text-muted transition-colors hover:border-accent/60 hover:text-text"
              >
                {ex}
              </button>
            ))}
          </div>
        )}
        {error && <p className="text-sm text-danger">{error}</p>}
        <div className="flex justify-end gap-2">
          <Button variant="ghost" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button onClick={build} disabled={busy || prompt.trim().length < 3}>
            {busy ? <Spinner className="h-4 w-4" /> : <Sparkles className="h-4 w-4" />} {busy ? 'Building...' : 'Build'}
          </Button>
        </div>
      </div>
    </Modal>
  )
}
