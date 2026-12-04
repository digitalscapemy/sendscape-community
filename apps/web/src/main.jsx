import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { BrowserRouter } from 'react-router-dom'
import './index.css'
import App from './App.jsx'
import { ThemeProvider } from './theme/ThemeContext'
import { AuthProvider } from './auth/AuthContext'
import ErrorBoundary from './components/ErrorBoundary'
import { reloadForNewBuild } from './lib/staleBuild'
import { docIdFromPath, loadDocBody } from './docs/DocsRoute'

// Vite fires this when a chunk's preloaded dependency (JS or CSS) 404s - the
// same "tab predates the deploy" case lazyPage handles for the page chunk.
window.addEventListener('vite:preloadError', (event) => {
  if (reloadForNewBuild()) event.preventDefault()
})

// A docs page body is its own chunk. Load the current one BEFORE the first
// render: render() replaces the prerendered HTML, so rendering first would
// swap the visible article for a placeholder. Until then the static HTML stays.
// (A promise, not top-level await: the build target predates it.)
function start() {
  // Keep this provider stack in sync with src/entry-server.jsx, which renders
  // the same tree at build time to prerender the public routes.
  createRoot(document.getElementById('root')).render(
  <StrictMode>
    <ThemeProvider>
      {/* Last line of defence: a render error anywhere used to unmount the
          whole root and leave a blank page. */}
      <ErrorBoundary>
        <AuthProvider>
          <BrowserRouter>
            <App />
          </BrowserRouter>
        </AuthProvider>
      </ErrorBoundary>
    </ThemeProvider>
  </StrictMode>,
  )
}

const docId = docIdFromPath(window.location.pathname)
if (docId) loadDocBody(docId).then(start)
else start()
