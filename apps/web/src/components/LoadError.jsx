import { Link } from 'react-router-dom'
import { AlertTriangle, SearchX } from 'lucide-react'
import { Button, Card } from './ui'

/**
 * What a data page renders when its first load failed - instead of holding the
 * skeleton forever, which reads as "still loading" no matter how long you wait.
 * A 404 gets a not-found message and a way back; anything else gets Retry.
 *
 * Pages keep `error` next to their data and render this when it is set:
 *   if (error) return <LoadError error={error} onRetry={load} backTo={dash(account, '/domains')} />
 */
export default function LoadError({ error, onRetry, backTo, backLabel = 'Back', title }) {
  const status = error?.response?.status
  const notFound = status === 404
  const Icon = notFound ? SearchX : AlertTriangle

  return (
    <Card className="mx-auto mt-6 flex max-w-md flex-col items-center px-6 py-10 text-center">
      <Icon className="mb-3 h-8 w-8 text-muted" aria-hidden="true" />
      <h2 className="text-sm font-semibold text-text">
        {title || (notFound ? 'Not found' : 'Could not load this page')}
      </h2>
      <p className="mt-1 text-sm text-muted">
        {notFound
          ? 'It may have been deleted, or the link is wrong.'
          : error?.response?.data?.message && status && status < 500
            ? error.response.data.message
            : 'Something went wrong on our side or the connection dropped. Try again in a moment.'}
      </p>
      <div className="mt-4 flex flex-wrap justify-center gap-2">
        {!notFound && onRetry && (
          <Button size="sm" onClick={onRetry}>
            Try again
          </Button>
        )}
        {backTo && (
          <Link to={backTo}>
            <Button size="sm" variant="outline">
              {backLabel}
            </Button>
          </Link>
        )}
      </div>
    </Card>
  )
}
