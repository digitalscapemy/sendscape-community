import { Component } from 'react'
import { isChunkLoadError, reloadForNewBuild } from '../lib/staleBuild'
import { SUPPORT_EMAIL } from '../lib/snippets'

/**
 * Catches a render-time throw so one broken component cannot blank the whole
 * app. Twice that has happened in production with no console error the
 * customer could see (an identifier out of scope, a function that did not
 * exist) - React unmounts the root on an uncaught render error.
 *
 * Shell wraps its <Outlet> in one keyed by the route, so navigating away from
 * a broken page recovers on its own; main.jsx wraps the root as a last line.
 */
export default class ErrorBoundary extends Component {
  state = { error: null }

  static getDerivedStateFromError(error) {
    return { error }
  }

  componentDidCatch(error, info) {
    // A chunk deployed away under an open tab is not a bug in the page -
    // reload into the new build (once; see lib/staleBuild.js).
    if (isChunkLoadError(error) && reloadForNewBuild()) return
    console.error('Render error', error, info?.componentStack)
  }

  render() {
    if (!this.state.error) return this.props.children

    return (
      <div className="flex min-h-[50vh] items-center justify-center bg-bg px-4">
        <div className="max-w-sm text-center">
          <h2 className="text-base font-semibold text-text">Something went wrong</h2>
          <p className="mt-1 text-sm text-muted">
            This page hit an unexpected error. Reloading usually fixes it; if it keeps happening, email
            {`${SUPPORT_EMAIL}`}.
          </p>
          <button
            type="button"
            onClick={() => window.location.reload()}
            className="mt-4 inline-flex h-10 items-center rounded-lg bg-accent px-4 text-sm font-medium text-accent-fg hover:opacity-90"
          >
            Reload
          </button>
        </div>
      </div>
    )
  }
}
