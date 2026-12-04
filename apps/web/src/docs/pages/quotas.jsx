import { Code, H2, P } from '../ui'

// Community edition: limits are set by the instance operator. Sendscape
// Cloud replaces this page with its plans (src/cloud/docs/quotas.jsx).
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
    </>
  )
}
