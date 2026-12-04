import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

// https://vite.dev/config/
export default defineConfig({
  plugins: [react(), tailwindcss()],
  build: {
    // Never inline fonts as data: URLs - the CSP is font-src 'self', which
    // blocks them (the 2 kB JetBrains Mono cyrillic-ext subset was the one
    // under the 4 kB default). undefined = Vite's default for everything else.
    assetsInlineLimit: (file) => (file.endsWith('.woff2') ? false : undefined),
  },
  server: {
    // Fixed port so Sendscape doesn't collide with other local projects
    // (other projects often hold 5173 and 5174). strictPort fails loudly instead
    // of silently bumping to a wrong port.
    port: 5175,
    strictPort: true,
    proxy: {
      // Sendscape backend runs on 8002 (8000/8001 are taken by other apps).
      '/api': 'http://localhost:8002',
      '/sanctum': 'http://localhost:8002',
    },
  },
})
