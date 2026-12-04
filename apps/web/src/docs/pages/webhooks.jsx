import { Link } from 'react-router-dom'
import { LOG_RETENTION_DAYS, WEBHOOK_EVENTS, WEBHOOK_EXAMPLE, WEBHOOK_RETRY_SCHEDULE, WEBHOOK_VERIFY_NODE, WEBHOOK_VERIFY_PHP } from '../../lib/docsData'
import { Code, DocTable, H2, P, Snippet } from '../ui'

export default function Webhooks() {
  return (
    <>
      <P>
        Register an HTTPS endpoint under{' '}
        <Link to="/user/webhooks" className="text-accent hover:underline">Webhooks</Link> and Sendscape POSTs a
        signed JSON event every time one of your emails moves - delivered, bounced, complained and more. Answer any
        2xx within 10 seconds; failures are retried for about a day.
      </P>
      <DocTable {...WEBHOOK_EVENTS} />
      <H2 id="example">A delivery</H2>
      <Snippet tabs={[{ label: 'email.bounced', code: WEBHOOK_EXAMPLE }]} />
      <H2 id="verify-signature">Verify the signature</H2>
      <P>
        <Code>Sendscape-Signature</Code> is <Code>v1=</Code> plus HMAC-SHA256 over{' '}
        <Code>{'{timestamp}.{raw body}'}</Code> with your endpoint secret. Hash the exact bytes you received,
        compare in constant time, and reject timestamps more than 5 minutes off.
      </P>
      <Snippet tabs={[{ label: 'PHP', code: WEBHOOK_VERIFY_PHP }, { label: 'Node.js', code: WEBHOOK_VERIFY_NODE }]} />
      <H2 id="retries">Retries</H2>
      <DocTable {...WEBHOOK_RETRY_SCHEDULE} />
      <P>
        After 50 consecutive final failures the endpoint is switched off and you are emailed; re-enable it from the
        dashboard once it is reachable. Logs are kept {LOG_RETENTION_DAYS.free} days on Free and{' '}
        {LOG_RETENTION_DAYS.paid} on paid plans; webhook delivery history for 30.
      </P>
    </>
  )
}
