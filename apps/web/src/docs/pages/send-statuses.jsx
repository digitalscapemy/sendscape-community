import { Link } from 'react-router-dom'
import StatusPill from '../../components/StatusPill'
import { SEND_STATUSES } from '../../lib/docsData'
import { Code, DocLink, DocTable, P } from '../ui'

export default function SendStatuses() {
  return (
    <>
      <P>
        Every message gets a status on the{' '}
        <Link to="/user/emails" className="text-accent hover:underline">Email Logs</Link> page. Most sends start as
        Accepted and move on once the receiving server reports back.
      </P>
      <DocTable
        {...SEND_STATUSES}
        rows={SEND_STATUSES.rows.map(([status, meaning]) => [<StatusPill key={status} status={status} />, meaning])}
      />
      <P className="mt-3">
        The <Code>Failed</Code> tab lists both Failed and Rejected messages - they are the two ways a send can not go
        out. Click any row to open its details, which include the exact reason. The codes behind a rejection are the
        same ones the API returns: <DocLink to="api-errors">see Errors</DocLink>.
      </P>
      <P>
        Bounced and Complained addresses go straight onto your suppression list - see{' '}
        <DocLink to="deliverability">Suppressions and deliverability</DocLink> for what that means for your account.
      </P>
      <P>
        Broadcast emails appear here too (channel <Code>broadcast</Code>). Each broadcast&apos;s own page adds two
        fan-out states you will not see in Email Logs: <Code>Pending</Code> (queued, not yet sent) and{' '}
        <Code>Skipped</Code> (the contact unsubscribed or was suppressed by the time we reached them).
      </P>
    </>
  )
}
