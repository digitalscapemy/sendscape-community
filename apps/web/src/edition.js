// The edition seam. Sendscape Cloud plugs in through src/cloud/index.jsx
// (billing, affiliate, the marketing site, the SaaS operator pages). A
// Community build has no src/cloud folder: the glob below finds nothing and
// every hook falls back to "nothing extra".
//
// Core never imports from src/cloud directly - only through this file - so
// deleting that folder always leaves a working app (CI builds both).
const found = import.meta.glob('./cloud/index.jsx', { eager: true })
const cloud = Object.values(found)[0]?.default ?? null

export const EDITION = cloud ? 'cloud' : 'community'

// Docs bodies the edition replaces, by page id (src/cloud/docs/<id>.jsx).
export const editionDocLoaders = Object.fromEntries(
  Object.entries(import.meta.glob('./cloud/docs/*.jsx')).map(([path, load]) => [path.match(/([^/]+)\.jsx$/)[1], load]),
)
export const isCloud = cloud !== null

const none = () => null

export const edition = {
  // <Route> fragments placed in App.jsx: public pages (the marketing site),
  // extra dashboard and superadmin pages, and the catch-all element.
  publicRoutes: cloud?.publicRoutes ?? none,
  dashboardRoutes: cloud?.dashboardRoutes ?? none,
  superadminRoutes: cloud?.superadminRoutes ?? none,
  notFoundElement: cloud?.notFoundElement ?? null,
  // Rendered once inside the router, above the routes.
  RouterExtras: cloud?.RouterExtras ?? none,

  // Navigation: extra sidebar entries ({ after, ...item }), extra tabs per
  // section ({ at, ...tab }) and Cmd-K commands.
  dashboardNav: cloud?.dashboardNav ?? [],
  superadminNav: cloud?.superadminNav ?? [],
  sections: cloud?.sections ?? {},
  commands: cloud?.commands ?? [],

  // Superadmin > Users > one user: the limits card (Cloud: plans + limits),
  // extra cards beside it, extra KPI tiles and Account fact rows.
  userBillingTabLabel: cloud?.userBillingTabLabel ?? 'Limits',
  UserLimitsCard: cloud?.UserLimitsCard ?? null,
  UserBillingCards: cloud?.UserBillingCards ?? null,
  userKpis: cloud?.userKpis ?? (() => []),
  userFacts: cloud?.userFacts ?? (() => []),

  // Superadmin > Integrations tiles ({ after, key, ... }) for these configs.
  integrationTiles: cloud?.integrationTiles ?? (() => []),

  // The dashboard sidebar widget (Cloud: plan and usage).
  SidebarWidget: cloud?.SidebarWidget ?? null,
  // A notice above every dashboard page (Cloud: brand verification holds).
  DashboardNotice: cloud?.DashboardNotice ?? null,

  // Signup: extra /auth/register fields, extra OAuth state params, what runs
  // once an account exists ('email' | 'social'), and a notice above the form.
  signupFields: cloud?.signupFields ?? (() => ({})),
  socialParams: cloud?.socialParams ?? (() => ({})),
  afterSignup: cloud?.afterSignup ?? (() => {}),
  SignupNotice: cloud?.SignupNotice ?? none,
  signupSubtitle: cloud?.signupSubtitle ?? 'Start sending in minutes',

  // Docs: the step-by-step guide that pairs with a doc page, if any.
  guideForDoc: cloud?.guideForDoc ?? none,
  // The 404 page. Null = Community's plain one.
  NotFound: cloud?.NotFound ?? null,
  // Build-time prerender of the public site (scripts/prerender.mjs).
  setSeoConfig: cloud?.setSeoConfig ?? (() => {}),
}

// Insert `extras` ({ after: key, ...item }) into a list. `key` matches an
// item's `section`, `to` or `key`; no match (or no `after`) appends.
export function withExtras(list, extras) {
  const out = [...list]
  for (const { after, ...item } of extras) {
    const i = after === undefined ? -1 : out.findIndex((x) => x.section === after || x.to === after || x.key === after)
    if (i === -1) out.push(item)
    else out.splice(i + 1, 0, item)
  }
  return out
}
