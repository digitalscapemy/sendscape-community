# Sendscape dashboard

React + Vite single-page app: the customer dashboard, the instance admin
(superadmin) and the developer docs.

```bash
npm ci
npm run dev      # http://localhost:5175, proxies /api to the API on :8002
npm run lint
npm run build
```

Build-time settings (`VITE_*`): `VITE_PUBLIC_API_URL`, `VITE_SITE_URL` and
`VITE_SMTP_HOST` are baked into the quickstart snippets and docs.
`VITE_SUPPORT_EMAIL`, `VITE_SANDBOX_DOMAIN` and `VITE_SANDBOX_FROM` default
to addresses derived from `VITE_SITE_URL`.

`src/edition.js` is the seam an edition plugs into (routes, navigation,
signup hooks); without one, the app is Sendscape Community.
