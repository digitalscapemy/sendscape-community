import { SMTP_SETTINGS } from '../../lib/docsData'
import { SMTP_HOST } from '../../lib/snippets'
import { Callout, Code, DocLink, DocTable, H2, H3, P, Snippet, Strong, UL } from '../ui'

const AUTH_CODES = {
  head: ['Reply', 'Meaning', 'What to do'],
  rows: [
    ['535', 'Authentication failed: the username or password is wrong, the credential was deleted, or the account is suspended.', 'Check the credential. If you lost the password, create a new credential - passwords are shown once.'],
    ['454', 'Temporary: too many failed logins from your address, or a temporary problem on our side.', 'Wait a minute and retry. Your client should retry automatically.'],
    ['451', 'Temporary: the relay could not complete the request right now.', 'Retry. A 4xx reply never means your credentials are wrong.'],
  ],
}

export default function SmtpErrors({ smtpUsername }) {
  const check = `openssl s_client -starttls smtp -connect ${SMTP_HOST}:587 -crlf`

  return (
    <>
      <P>
        SMTP replies starting with <Code>4</Code> are temporary - retry later. Replies starting with <Code>5</Code> are
        permanent - retrying the same thing will fail again. These are the replies the Sendscape relay gives and how to
        fix the problems behind them.
      </P>

      <H2 id="settings">Check your settings first</H2>
      <DocTable head={SMTP_SETTINGS.head} rows={SMTP_SETTINGS.rows} />
      <P>
        Your username looks like <Code>{smtpUsername}</Code>. Credentials are under <Strong>Developers</Strong>, then{' '}
        <Strong>SMTP</Strong>, in the dashboard. See <DocLink to="smtp">SMTP relay</DocLink> for samples.
      </P>

      <H2 id="authentication">Authentication replies</H2>
      <DocTable head={AUTH_CODES.head} rows={AUTH_CODES.rows} />

      <H3 id="lockout">Lockout after failed logins</H3>
      <P>
        After 10 failed logins for the same username from the same IP address, that pair is locked out for about a
        minute and further attempts get <Code>454</Code>. A successful login resets the count. The lockout only
        applies to your client&apos;s IP, so someone guessing your password elsewhere cannot lock you out.
      </P>
      <P>
        Successful logins are never limited: clients that open a new connection and log in for every message work
        fine.
      </P>
      <Callout type="tip">
        If you see <Code>454</Code> repeatedly, an app is probably still using an old password. Find it, update it,
        and the lockout clears on its own.
      </Callout>

      <H2 id="rejected-messages">Rejected messages</H2>
      <P>
        After you log in, the relay runs every message through the same checks as the API. When a check fails, the
        message is refused and nothing is sent. It shows in your <DocLink to="send-logs">email log</DocLink> as
        Rejected, with the reason in its error. Common reasons:
      </P>
      <UL>
        <li>
          <Code>domain_not_verified</Code> - the From address is not on a verified domain. Use an address on your
          verified domain; in WordPress, turn on the SMTP plugin&apos;s &quot;force from email&quot; setting.
        </li>
        <li>
          <Code>recipient_suppressed</Code> - the recipient bounced or complained before. See{' '}
          <DocLink to="suppressions">Suppression list</DocLink>.
        </li>
        <li>
          <Code>quota_exceeded</Code> - your daily or monthly quota is used up. See{' '}
          <DocLink to="quotas">Limits and plans</DocLink>.
        </li>
        <li>
          <Code>account_paused</Code> - sending is paused on your account. Contact support.
        </li>
      </UL>
      <P>
        The meaning of every reason code is on the <DocLink to="api-errors">Errors</DocLink> page.
      </P>

      <H2 id="connection-problems">Connection and TLS problems</H2>
      <H3 id="use-port-587">Use port 587 with STARTTLS</H3>
      <P>
        The relay listens on port <Code>587</Code> only. Connect in plain text and upgrade with STARTTLS - in most
        clients that setting is called <Strong>TLS</Strong> or <Strong>STARTTLS</Strong>. Settings named{' '}
        <Strong>SSL</Strong> or implicit TLS are for port 465 and will hang or fail the handshake.
      </P>
      <H3 id="port-blocked">Connection times out</H3>
      <P>
        Many hosting providers and cloud platforms block outgoing SMTP, most often port 25 and sometimes 587 too.
        Sendscape does not use port 25. If connections to port 587 time out, ask your host to allow outgoing traffic on
        it, or send with the <DocLink to="http-api">HTTP API</DocLink> over HTTPS instead.
      </P>
      <H3 id="test-the-connection">Test the connection</H3>
      <P>This opens a STARTTLS session from your server, so you can see whether the port is reachable and the certificate is valid:</P>
      <Snippet code={check} label="Terminal" />
      <P>
        If it connects and prints the certificate chain, the network path is fine and the problem is in your
        client&apos;s settings. If it hangs, the port is blocked between you and the relay.
      </P>
    </>
  )
}
