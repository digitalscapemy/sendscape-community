import { Code, H2, P } from '../ui'

// Community edition: limits are set by the instance operator. Sendscape
// Cloud replaces this page with its plans (src/cloud/docs/quotas.jsx).
// Custom sending limit + domain disable: both editions (Cloud's quotas page
// renders this too).
export function SendingControlsDocs() {
  return (
    <>
      <H2 id="custom-limit">Custom sending limit</H2>
      <P>
        Set your own monthly cap below your plan limit, as a guard against a leaked API key or a loop in your code - on
        the Account health page or with <Code>PUT /v1/account/limit/custom</Code> and{' '}
        <Code>{'{"limit": 20000}'}</Code>. When it is reached, sends return <Code>429 custom_limit_reached</Code>.
        Re-enable sending for the rest of the period from the dashboard; the limit applies again from the next period.{' '}
        <Code>GET /v1/account/limit/custom</Code> shows the limit, what is used and whether sending is stopped.
      </P>
      <P className="mt-3">
        Because the cap protects you from a leaked key, an API key can only make it stricter: add a limit or lower the
        current one. Raising it, removing it (<Code>{'{"limit": null}'}</Code>) and re-enabling sending past it (
        <Code>PUT /v1/account/limit/custom/enable</Code>) are dashboard-only and return{' '}
        <Code>403 custom_limit_dashboard_only</Code> over the API. A key bound to one domain cannot change the limit at
        all (<Code>403 key_domain_bound</Code>), since it applies to every domain on the account.
      </P>

      <H2 id="domain-disable">Domain disable</H2>
      <P>
        Each sending domain is also judged on its own: when one domain&apos;s hard-bounce rate goes over 5% (10+ bounces)
        or its complaint rate over 0.08% (3+ complaints) on at least 100 sends in 24 hours, sending from that domain stops
        with <Code>403 domain_disabled</Code> while your other domains keep sending. Clean the list, then contact support
        to re-enable it.
      </P>
    </>
  )
}

export default function Quotas() {
  return (
    <>
      <H2 id="limits">Sending limits</H2>
      <P>
        Every account has a daily and a monthly sending limit, plus limits on sending domains, team seats, webhook
        endpoints and stored contacts. New accounts start with the instance defaults; the instance operator can change
        any account in superadmin &gt; Users. Your current usage and limits are on the dashboard overview.
      </P>
      <P className="mt-3">
        Quotas count recipients, not messages - every address in <Code>to</Code>, <Code>cc</Code> and{' '}
        <Code>bcc</Code> uses 1 from your quota, so one send to 10 addresses uses 10. A message that does not fit in what
        is left is refused whole. The daily quota resets at midnight in your account&apos;s quota timezone (set once at
        signup, locked); the monthly quota resets on your account&apos;s anniversary day. Sends over quota return{' '}
        <Code>429 quota_exceeded</Code> and nothing is queued - retry after the reset.
      </P>
      <P className="mt-3">
        Broadcasts count against the same quota, one unit per recipient. Sandbox sends never count.
      </P>

      <SendingControlsDocs />
    </>
  )
}
