import { useEffect, useState } from 'react'
import { CheckCircle2, CircleAlert, Lightbulb } from 'lucide-react'
import api from '../lib/api'
import { Spinner } from './ui'

// Deliverability Insights for one email (Resend's checklist), from
// GET /send-logs/{id}/insights: "attention" = fixes, "improvements" =
// recommendations. Rendered in the send-log drawer.
export default function DeliverabilityInsights({ logId }) {
  const [data, setData] = useState(null)
  const [failed, setFailed] = useState(false)

  useEffect(() => {
    if (!logId) return undefined
    let alive = true
    setData(null)
    setFailed(false)
    api
      .get(`/send-logs/${logId}/insights`)
      .then((r) => alive && setData(r.data.data))
      .catch(() => alive && setFailed(true))
    return () => {
      alive = false
    }
  }, [logId])

  if (failed) return null

  const attention = data?.attention ?? []
  const improvements = data?.improvements ?? []
  const toFix = attention.filter((c) => !c.pass)
  const toImprove = improvements.filter((c) => !c.pass)

  return (
    <div>
      <div className="mb-2 flex items-center justify-between">
        <div className="text-xs text-muted">Insights</div>
        {data && (
          <span className="text-xs text-muted">
            {toFix.length === 0 ? 'No issues found' : `${toFix.length} to fix`}
            {toImprove.length > 0 && ` · ${toImprove.length} to improve`}
          </span>
        )}
      </div>
      {!data ? (
        <div className="flex justify-center py-3">
          <Spinner />
        </div>
      ) : (
        <ul className="space-y-2">
          {[...toFix, ...toImprove, ...attention.filter((c) => c.pass), ...improvements.filter((c) => c.pass)].map((c) => {
            const fix = !c.pass && attention.includes(c)
            const Icon = c.pass ? CheckCircle2 : fix ? CircleAlert : Lightbulb
            const tone = c.pass ? 'text-success' : fix ? 'text-warning' : 'text-accent'
            return (
              <li key={c.key} className="flex gap-2">
                <Icon className={`mt-0.5 size-4 shrink-0 ${tone}`} aria-hidden="true" />
                <div className="min-w-0">
                  <div className="text-text">{c.title}</div>
                  {!c.pass && <p className="mt-0.5 break-words text-xs text-muted">{c.detail}</p>}
                </div>
              </li>
            )
          })}
          {!data.available && (
            <li className="text-xs text-muted">
              Message checks (links, size, plain text) are only available for emails sent after this feature launched.
            </li>
          )}
        </ul>
      )}
    </div>
  )
}
