import { CircleHelp, Gauge, Globe, Inbox, ListChecks, ShieldBan, Terminal } from 'lucide-react'
import { Card, CardGroup, DocLink, H2, P } from '../ui'

export default function KnowledgeBase() {
  return (
    <>
      <P>
        Short, practical answers for when something needs explaining or fixing. For endpoints and request fields, see
        the <DocLink to="http-api">API Reference</DocLink>.
      </P>

      <H2 id="deliverability">Deliverability</H2>
      <CardGroup>
        <Card title="Deliverability" to="deliverability" icon={Inbox}>
          How your sender reputation is protected, and how to land in the inbox.
        </Card>
        <Card title="Suppression list" to="suppressions" icon={ShieldBan}>
          Hard bounces, complaints, soft bounces and removing an address.
        </Card>
        <Card title="Email statuses" to="send-statuses" icon={ListChecks}>
          What accepted, delivered, delayed, bounced and rejected mean.
        </Card>
      </CardGroup>

      <H2 id="account">Account</H2>
      <CardGroup>
        <Card title="Limits and plans" to="quotas" icon={Gauge}>
          Daily and monthly limits, how recipients count and log retention.
        </Card>
      </CardGroup>

      <H2 id="troubleshooting">Troubleshooting</H2>
      <CardGroup cols={3}>
        <Card title="Email not arriving" to="email-not-arriving" icon={CircleHelp}>
          A step-by-step checklist.
        </Card>
        <Card title="Domain not verifying" to="domain-not-verifying" icon={Globe}>
          Common DNS mistakes and fixes.
        </Card>
        <Card title="SMTP errors" to="smtp-errors" icon={Terminal}>
          Reply codes and connection problems.
        </Card>
      </CardGroup>

      <P>
        Still stuck? <DocLink to="email-not-arriving" hash="contact-support">Contact support</DocLink> with the
        details and we will take a look.
      </P>
    </>
  )
}
