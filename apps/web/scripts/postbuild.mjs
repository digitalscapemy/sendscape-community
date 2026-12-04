// After `vite build`. Sendscape Cloud prerenders its public site
// (scripts/cloud/prerender.mjs). A Community build has no public site: every
// path is the app itself, so dist/index.html serves them all and there is
// nothing to prerender.
import { existsSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')

if (existsSync(join(ROOT, 'src/cloud/index.jsx')) && existsSync(join(ROOT, 'scripts/cloud/prerender.mjs'))) {
  await import('./cloud/prerender.mjs')
} else {
  console.log('postbuild: Community edition, no public site to prerender.')
}
