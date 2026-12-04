import { PLAN_BASES, num } from '../../lib/planCatalog'
import { Callout, DocLink, DocTable, H2, P, Step, Steps, Strong, UL } from '../ui'

const SEATS = {
  head: ['Plan', 'Seats'],
  rows: PLAN_BASES.data.map((p) => [p.label, num(p.seat_limit)]),
}

export default function Team() {
  return (
    <>
      <P>
        Invite teammates, contractors or clients to your Sendscape account so they can see its sending activity
        without sharing your login. Everyone signs in with their own Sendscape account; being on your team never
        changes their own account.
      </P>

      <H2 id="invite">Invite someone</H2>
      <Steps>
        <Step title="Open Team">
          Go to <Strong>Settings</Strong> in the sidebar, then <Strong>Team</Strong>, and click{' '}
          <Strong>Invite</Strong>.
        </Step>
        <Step title="Enter their email and a role">
          Sendscape emails them an invitation link. Pending invitations are listed on the Team page, where you can
          resend or revoke them.
        </Step>
        <Step title="They accept">
          The invitation is for that email address only - they must sign in (or sign up) with the same address to
          accept it. If they already have a Sendscape account, the invitation also appears as a banner in their dashboard. Once accepted, they switch to your account from the user menu.
        </Step>
      </Steps>
      <Callout type="note">
        Invitations expire after 7 days. Resend one from the Team page to send a fresh link, or ask the owner for a new
        invitation.
      </Callout>

      <H2 id="roles">Roles</H2>
      <P>
        The account owner is the person who created the account. There is exactly one owner, and the owner cannot be
        removed or changed. Invitations currently grant one role:
      </P>
      <DocTable
        head={['Role', 'What they can do']}
        rows={[
          ['Owner', 'Everything: domains, API keys, SMTP credentials, webhooks, contacts, broadcasts, billing, the team and account settings.'],
          ['Viewer', 'Read-only access to the overview, email logs, domains, suppressions and broadcasts. Viewers cannot see contacts, API keys, SMTP credentials or webhooks, and cannot change anything.'],
        ]}
      />
      <P>
        Viewer is deliberately safe to give to someone outside your company, such as an agency client: it never
        exposes your contact list or your credentials.
      </P>

      <H2 id="seats">Seats</H2>
      <P>
        Each plan includes a number of seats, and the owner takes one of them. Pending invitations count against
        seats too, so you cannot send more invitations than you have seats left.
      </P>
      <DocTable head={SEATS.head} rows={SEATS.rows} />
      <P>
        When every seat is taken, remove a member, revoke a pending invitation or upgrade your plan. Downgrading never
        removes anyone already on the team and never stops sending - it only blocks new invitations until you are
        under the limit. See <DocLink to="quotas">Limits and plans</DocLink>.
      </P>

      <H2 id="remove">Remove a member</H2>
      <UL>
        <li>The owner removes someone from the Team page. They lose access on their next request.</li>
        <li>Any member can leave an account themselves; their own account is not affected.</li>
        <li>
          API keys and SMTP credentials belong to the account, not to a person, so they keep working after someone
          leaves. Rotate any credential a departing teammate had access to - see{' '}
          <DocLink to="api-keys" hash="revoke">Revoke a key</DocLink>.
        </li>
      </UL>
    </>
  )
}
