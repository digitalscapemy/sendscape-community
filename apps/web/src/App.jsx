import { Suspense, useEffect, useRef } from 'react'
import { Navigate, Route, Routes, useLocation } from 'react-router-dom'
import { useAuth } from './auth/AuthContext'
import { Spinner } from './components/ui'
import { dashboardBase } from './lib/paths'
import { lazyPage } from './lib/staleBuild'
import QuotaTimezoneGate from './components/QuotaTimezoneGate'
import UnderReviewGate from './components/UnderReviewGate'
import VerifyEmailGate from './components/VerifyEmailGate'
import SectionLayout from './components/SectionLayout'
import NotFound from './pages/NotFound'
import { edition, isCloud } from './edition'
// Eager, like every public page: the prerender renders it synchronously.
import DocsRoute from './docs/DocsRoute'

// Public pages are imported eagerly: they are prerendered with renderToString,
// and they are what a first visit loads. Everything behind a login is a lazy
// chunk, so the marketing pages no longer download the dashboard, the
// superadmin panel or the broadcast editor.
const AppShell = lazyPage(() => import('./components/AppShell'))
const SuperadminShell = lazyPage(() => import('./components/SuperadminShell'))
const Login = lazyPage(() => import('./pages/Login'))
const Register = lazyPage(() => import('./pages/Register'))
const ForgotPassword = lazyPage(() => import('./pages/ForgotPassword'))
const ResetPassword = lazyPage(() => import('./pages/ResetPassword'))
const AuthCallback = lazyPage(() => import('./pages/AuthCallback'))
const EmailPreferences = lazyPage(() => import('./pages/EmailPreferences'))
const Invite = lazyPage(() => import('./pages/Invite'))
const Team = lazyPage(() => import('./pages/Team'))
const Unsubscribe = lazyPage(() => import('./pages/Unsubscribe'))
const Overview = lazyPage(() => import('./pages/Overview'))
const Domains = lazyPage(() => import('./pages/Domains'))
const DomainDetail = lazyPage(() => import('./pages/DomainDetail'))
const ApiKeys = lazyPage(() => import('./pages/ApiKeys'))
const AiAssistants = lazyPage(() => import('./pages/AiAssistants'))
const OAuthContinue = lazyPage(() => import('./pages/OAuthContinue'))
const SmtpCredentials = lazyPage(() => import('./pages/SmtpCredentials'))
const Webhooks = lazyPage(() => import('./pages/Webhooks'))
const SendLog = lazyPage(() => import('./pages/SendLog'))
const ReceivedEmails = lazyPage(() => import('./pages/ReceivedEmails'))
const Suppressions = lazyPage(() => import('./pages/Suppressions'))
const Contacts = lazyPage(() => import('./pages/Contacts'))
const Broadcasts = lazyPage(() => import('./pages/Broadcasts'))
const BroadcastCompose = lazyPage(() => import('./pages/BroadcastCompose'))
const BroadcastDetail = lazyPage(() => import('./pages/BroadcastDetail'))
const Automations = lazyPage(() => import('./pages/Automations'))
const AutomationEditor = lazyPage(() => import('./pages/AutomationEditor'))
const Events = lazyPage(() => import('./pages/Events'))
const Health = lazyPage(() => import('./pages/Health'))
const Appeals = lazyPage(() => import('./pages/Appeals'))
const AppealNew = lazyPage(() => import('./pages/AppealNew'))
const AppealDetail = lazyPage(() => import('./pages/AppealDetail'))
const Settings = lazyPage(() => import('./pages/Settings'))
const MyProfile = lazyPage(() => import('./pages/MyProfile'))
const SuperadminOverview = lazyPage(() => import('./pages/superadmin/Overview'))
const SuperadminEmailMetrics = lazyPage(() => import('./pages/superadmin/EmailMetrics'))
const SuperadminUsers = lazyPage(() => import('./pages/superadmin/Users'))
const SuperadminUserDetail = lazyPage(() => import('./pages/superadmin/UserDetail'))
const SuperadminBans = lazyPage(() => import('./pages/superadmin/Bans'))
const SuperadminBlockedDomains = lazyPage(() => import('./pages/superadmin/BlockedDomains'))
const SuperadminSuppressions = lazyPage(() => import('./pages/superadmin/Suppressions'))
const SuperadminBulkSends = lazyPage(() => import('./pages/superadmin/BulkSends'))
const SuperadminFastLaneRequests = lazyPage(() => import('./pages/superadmin/FastLaneRequests'))
const SuperadminSendLog = lazyPage(() => import('./pages/superadmin/SendLog'))
const SuperadminBroadcasts = lazyPage(() => import('./pages/superadmin/Broadcasts'))
const SuperadminAnnouncements = lazyPage(() => import('./pages/superadmin/Announcements'))
const SuperadminEmailTemplates = lazyPage(() => import('./pages/superadmin/EmailTemplates'))
const SuperadminEmailTemplateEditor = lazyPage(() => import('./pages/superadmin/EmailTemplateEditor'))
const SuperadminDomainCleanup = lazyPage(() => import('./pages/superadmin/DomainCleanup'))
const SuperadminRegions = lazyPage(() => import('./pages/superadmin/Regions'))
const SuperadminSesAccounts = lazyPage(() => import('./pages/superadmin/SesAccounts'))
const SuperadminIntegrations = lazyPage(() => import('./pages/superadmin/Integrations'))
const SuperadminApiTokens = lazyPage(() => import('./pages/superadmin/ApiTokens'))
const SuperadminAppeals = lazyPage(() => import('./pages/superadmin/Appeals'))
const SuperadminAppealReview = lazyPage(() => import('./pages/superadmin/AppealReview'))
const SuperadminPolicies = lazyPage(() => import('./pages/superadmin/Policies'))

function FullPageSpinner() {
  return (
    <div className="flex h-full items-center justify-center">
      <Spinner />
    </div>
  )
}

function Protected({ children }) {
  const { user, loading } = useAuth()
  const location = useLocation()

  if (loading) {
    return <FullPageSpinner />
  }

  if (!user) {
    // Remember where they were headed. The public docs link into /user/*, so a
    // logged-out reader clicking "Domains" should land there after signing in.
    const next = `${location.pathname}${location.search}${location.hash}`
    return <Navigate to={`/login?next=${encodeURIComponent(next)}`} replace />
  }

  if (user.under_review && !user.is_superadmin) return <UnderReviewGate />

  // Nothing past this point works for an unproven address - the backend 403s
  // every dashboard route until the emailed code is entered. Superadmins are
  // exempt there, so they are exempt here too.
  if (user.email_verified === false && !user.is_superadmin) return <VerifyEmailGate />

  // Suspended: limited mode. The backend answers 403 everywhere except
  // health and appeals, so only those pages are reachable here.
  if (user.is_suspended && !user.is_superadmin && !isLimitedModePath(location.pathname)) {
    return <Navigate to="/user/health" replace />
  }

  // No daily-quota timezone yet (accounts that predate signup capturing it,
  // Google sign-ins): a required popup over the dashboard. Keyed on the
  // PERSON - every user row is an account, and it is theirs to set.
  return (
    <>
      {children}
      {!user.quota_timezone && <QuotaTimezoneGate />}
    </>
  )
}

// The only dashboard pages a suspended account can open (backend: the
// suspended.self route group).
const LIMITED_MODE = /^\/user\/(health|appeals)(\/|$)/
function isLimitedModePath(pathname) {
  return LIMITED_MODE.test(pathname)
}

// The docs moved from /admin/docs (and /user/docs) to the public /docs. Keep old bookmarks and
// deep links (e.g. Emails -> #send-statuses) working, hash included.
function RedirectToDocs() {
  const { hash } = useLocation()
  return <Navigate to={`/docs${hash}`} replace />
}

// Old /user/{username}/rest links -> /user/rest, query and hash kept. Only
// reached when no real dashboard route matches: React Router ranks the static
// children of /user (domains, billing, ...) above this dynamic :username/*.
function LegacyUserRedirect() {
  const location = useLocation()
  const rest = location.pathname.replace(/^\/user\/[^/]*/, '')
  return <Navigate to={`/user${rest}${location.search}${location.hash}`} replace />
}

// The dashboard moved from /admin/* to /user/*. Keep old bookmarks, emailed
// links and payment-gateway return URLs working, query and hash kept.
function LegacyAdminRedirect() {
  const location = useLocation()
  const rest = location.pathname.replace(/^\/admin/, '')
  return <Navigate to={`/user${rest}${location.search}${location.hash}`} replace />
}

// UX-only gate: the backend 403s non-superadmins on every /api/superadmin route.
function ProtectedSuperadmin({ children }) {
  const { user, loading } = useAuth()
  if (loading) {
    return <FullPageSpinner />
  }
  if (!user) return <Navigate to="/login" replace />
  return user.is_superadmin ? children : <Navigate to={dashboardBase(user)} replace />
}

// The dashboard's child routes.
function dashboardRoutes() {
  return (
    <>
      <Route index element={<Overview />} />
      <Route element={<SectionLayout section="logs" />}>
        <Route path="emails" element={<SendLog />} />
        <Route path="received" element={<ReceivedEmails />} />
      </Route>
      <Route path="broadcasts" element={<Broadcasts />} />
      <Route path="broadcasts/new" element={<BroadcastCompose />} />
      <Route path="broadcasts/:id" element={<BroadcastDetail />} />
      <Route element={<SectionLayout section="automations" />}>
        <Route path="automations" element={<Automations />} />
        <Route path="events" element={<Events />} />
      </Route>
      {/* The canvas wants the whole height - no tab row above it. */}
      <Route path="automations/:id" element={<AutomationEditor />} />
      <Route path="domains" element={<Domains />} />
      <Route element={<SectionLayout section="health" />}>
        <Route path="health" element={<Health />} />
        <Route path="appeals" element={<Appeals />} />
      </Route>
      <Route path="appeals/new" element={<AppealNew />} />
      <Route path="appeals/:id" element={<AppealDetail />} />
      <Route path="domains/:id" element={<DomainDetail />} />
      <Route path="profile" element={<MyProfile />} />
      {/* Sidebar sections (lib/sections.js): one entry, these pages as tabs.
          Pathless layout routes, so every URL is unchanged. */}
      <Route element={<SectionLayout section="audience" />}>
        <Route path="contacts" element={<Contacts />} />
        <Route path="suppressions" element={<Suppressions />} />
      </Route>
      <Route element={<SectionLayout section="developers" />}>
        <Route path="api-keys" element={<ApiKeys />} />
        <Route path="smtp" element={<SmtpCredentials />} />
        <Route path="webhooks" element={<Webhooks />} />
        <Route path="ai" element={<AiAssistants />} />
      </Route>
      <Route element={<SectionLayout section="settings" />}>
        <Route path="settings" element={<Settings />} />
        <Route path="team" element={<Team />} />
      </Route>
      {edition.dashboardRoutes()}
    </>
  )
}

// Resets the window scroll on client-side route changes. The SPA otherwise
// keeps the previous page's scroll offset, so tapping a link near the bottom of
// one page (e.g. "See full pricing" -> /pricing) opens the next page
// mid-scroll. DocsShell keeps its own [pathname, hash] effect, authoritative
// for docs hash behaviour; this covers every other route.
//
// Skips the very first run (prev pathname tracked in a ref). That is the safer
// choice: the first paint is a prerendered/hash-anchored URL the visitor landed
// on directly, and forcing scroll-to-top there would fight the browser's own
// anchor jump. Only genuine in-app navigations reset.
function ScrollToTop() {
  const { pathname, hash } = useLocation()
  const prevPath = useRef(null)

  useEffect(() => {
    const firstRun = prevPath.current === null
    prevPath.current = pathname
    if (firstRun) return

    if (hash) {
      document.getElementById(hash.slice(1))?.scrollIntoView()
      return
    }
    try {
      window.scrollTo({ top: 0, left: 0, behavior: 'instant' })
    } catch {
      // Older browsers reject the options object - plain two-arg form.
      window.scrollTo?.(0, 0)
    }
  }, [pathname, hash])

  return null
}

// The router itself lives one level up (BrowserRouter in main.jsx, StaticRouter
// in entry-server.jsx) so the same route table can be prerendered at build time.
export default function App() {
  return (
    <>
      {/* Edition extras (Cloud: referral capture, SEO sync). Inside the
          router, above the routes, so they also see a URL that falls through
          to the catch-all. */}
      <edition.RouterExtras />
      <ScrollToTop />
      {/* Only the auth pages suspend at this level - dashboard pages suspend
          inside Shell, under the sidebar. */}
      <Suspense fallback={<FullPageSpinner />}>
      <Routes>
        {/* Public */}
      {/* The public site (Cloud: the marketing pages and policies). A
          Community install has no homepage of its own: / goes to sign-in. */}
      {edition.publicRoutes()}
      {!isCloud && <Route path="/" element={<Navigate to="/login" replace />} />}
      <Route path="/login" element={<Login />} />
      <Route path="/register" element={<Register />} />
      <Route path="/forgot-password" element={<ForgotPassword />} />
      <Route path="/reset-password" element={<ResetPassword />} />
      <Route path="/auth/callback" element={<AuthCallback />} />
      {/* Connecting an AI assistant: the API host's OAuth consent screen
          sends a signed-out person here to sign in, then back. */}
      <Route path="/oauth/continue" element={<OAuthContinue />} />
      <Route path="/docs" element={<DocsRoute />} />
      <Route path="/docs/:slug" element={<DocsRoute />} />
      {/* Must stay outside the /user block below, or the redirect itself
          would demand a login before it could fire. */}
      <Route path="/admin/docs" element={<RedirectToDocs />} />
      <Route path="/user/docs" element={<RedirectToDocs />} />
      {/* Must stay above the catch-all: it's a public, unauthenticated page. */}
      <Route path="/unsubscribe/:token" element={<Unsubscribe />} />
      {/* Same, and deliberately a different path from /unsubscribe: this one
          opts out of OUR product email, not a customer's audience. */}
      <Route path="/email-preferences/:token" element={<EmailPreferences />} />
      {/* Public: the invitee may not have an account yet. */}
      <Route path="/invite/:token" element={<Invite />} />

      {/* Dashboard URLs used to be /user/{username}/*. Usernames are gone;
          keep old bookmarks and emailed links working. */}
      <Route path="/user/:username/*" element={<LegacyUserRedirect />} />
      {/* The dashboard lived at /admin/* before it moved to /user/*. */}
      <Route path="/admin/*" element={<LegacyAdminRedirect />} />

      {/* The customer dashboard. The acting account is chosen in AuthContext,
          not the URL - authorisation is the Sanctum session plus
          ResolveAccount on every API call (see src/lib/paths.js). */}
      <Route
        path="/user"
        element={
          <Protected>
            <AppShell />
          </Protected>
        }
      >
        {dashboardRoutes()}
      </Route>

      {/* Superadmin (platform operators) lives under /superadmin */}
      <Route
        path="/superadmin"
        element={
          <ProtectedSuperadmin>
            <SuperadminShell />
          </ProtectedSuperadmin>
        }
      >
        <Route index element={<SuperadminOverview />} />
        {/* Grouped sidebar sections (lib/sections.js 'sa.*'): pathless layout
            routes, so every URL is unchanged. */}
        <Route element={<SectionLayout section="sa.analytics" base="/superadmin" />}>
          <Route path="metrics" element={<SuperadminEmailMetrics />} />
        </Route>
        {/* Appeals: its own sidebar entry with the open count (SuperadminShell). */}
        <Route path="appeals" element={<SuperadminAppeals />} />
        <Route element={<SectionLayout section="sa.trust" base="/superadmin" />}>
          <Route path="policies" element={<SuperadminPolicies />} />
          <Route path="fast-lane" element={<SuperadminFastLaneRequests />} />
        </Route>
        <Route path="appeals/:id" element={<SuperadminAppealReview />} />
        <Route element={<SectionLayout section="sa.users" base="/superadmin" />}>
          <Route path="users" element={<SuperadminUsers />} />
          <Route path="users/:id" element={<SuperadminUserDetail />} />
          <Route path="bans" element={<SuperadminBans />} />
          <Route path="email-domains" element={<SuperadminBlockedDomains key="email" kind="email" />} />
        </Route>
        <Route path="emails" element={<SuperadminSendLog />} />
        <Route path="broadcasts" element={<SuperadminBroadcasts />} />
        <Route element={<SectionLayout section="sa.deliverability" base="/superadmin" />}>
          <Route path="suppressions" element={<SuperadminSuppressions />} />
          <Route path="bulk-sends" element={<SuperadminBulkSends />} />
          <Route path="blocked-domains" element={<SuperadminBlockedDomains key="sending" kind="sending" />} />
          <Route path="domain-cleanup" element={<SuperadminDomainCleanup />} />
          <Route path="regions" element={<SuperadminRegions />} />
          <Route path="ses-accounts" element={<SuperadminSesAccounts />} />
        </Route>
        <Route element={<SectionLayout section="sa.messaging" base="/superadmin" />}>
          <Route path="announcements" element={<SuperadminAnnouncements />} />
          <Route path="email-templates" element={<SuperadminEmailTemplates />} />
        </Route>
        {/* The template editor wants the full page - no tab row above it. */}
        <Route path="email-templates/:key" element={<SuperadminEmailTemplateEditor />} />
        <Route element={<SectionLayout section="sa.settings" base="/superadmin" />}>
          <Route path="integrations" element={<SuperadminIntegrations />} />
          <Route path="api-tokens" element={<SuperadminApiTokens />} />
        </Route>
        {edition.superadminRoutes()}
      </Route>

        {/* Edition catch-all (Cloud: CMS pages from superadmin > SEO), else a
            real "not found" page. */}
        <Route path="*" element={edition.notFoundElement ?? <NotFound />} />
      </Routes>
      </Suspense>
    </>
  )
}
