import { StrictMode } from 'react'
import { renderToString } from 'react-dom/server'
import { StaticRouter } from 'react-router-dom'
import App from './App.jsx'
import { ThemeProvider } from './theme/ThemeContext'
import { AuthProvider } from './auth/AuthContext'
import ErrorBoundary from './components/ErrorBoundary'
import { docIdFromPath, loadDocBody } from './docs/DocsRoute'

// Re-exported so scripts/prerender.mjs seeds the SAME module instance the
// bundled app reads (the SSR build inlines its own copy of seoConfig.js).
import { edition } from './edition'
export const setSeoConfig = (...args) => edition.setSeoConfig(...args)

// Docs bodies are lazy chunks (src/docs/DocsRoute.jsx); renderToString cannot
// wait for them, so the prerender awaits preload(url) before render(url).
export async function preload(url) {
  const id = docIdFromPath(url)
  if (id) await loadDocBody(id)
}

// Build-time entry point, mirroring main.jsx but with a StaticRouter instead of
// a BrowserRouter. Used by scripts/prerender.mjs to turn the public routes into
// real HTML. Effects never run here, so every page renders in its logged-out
// state - which is exactly what a crawler should see.
export function render(url) {
  return renderToString(
    <StrictMode>
      <ThemeProvider>
        <ErrorBoundary>
          <AuthProvider>
            <StaticRouter location={url}>
              <App />
            </StaticRouter>
          </AuthProvider>
        </ErrorBoundary>
      </ThemeProvider>
    </StrictMode>
  )
}
