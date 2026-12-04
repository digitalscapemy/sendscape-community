import { SMTP_HOST } from '../../lib/snippets'
import { Callout, Code, DocLink, H2, P, Snippet, Step, Steps, Strong, UL } from '../ui'

export default function Supabase({ fromDomain, smtpUsername }) {
  const settings = `Sender email:  hello@${fromDomain}
Sender name:   Acme
Host:          ${SMTP_HOST}
Port number:   587
Username:      ${smtpUsername}
Password:      YOUR_SMTP_PASSWORD`

  return (
    <>
      <P>
        Supabase Auth sends sign-up confirmations, magic links and password resets with a built-in mail service meant
        for testing. Turn on custom SMTP in your project&apos;s authentication settings and they go through Sendscape,
        from your own domain, instead.
      </P>

      <H2 id="setup">Set it up</H2>
      <Steps>
        <Step title="Verify your domain">
          Add your domain under <Strong>Domains</Strong> in the Sendscape dashboard and publish the DNS records it
          shows. See <DocLink to="verify-domain">Verify a domain</DocLink>.
        </Step>
        <Step title="Create an SMTP credential">
          Go to <Strong>Developers</Strong>, then <Strong>SMTP</Strong>, and create a credential. Copy the username and
          password straight away - the password is shown once.
        </Step>
        <Step title="Turn on custom SMTP in Supabase">
          In the Supabase dashboard, open your project&apos;s Authentication settings, find <Strong>SMTP Settings</Strong>{' '}
          and turn on custom SMTP. Enter these values and save:
          <Snippet code={settings} label="Supabase custom SMTP" />
        </Step>
        <Step title="Test it">
          Trigger a magic link or a password reset, then find the email under <Strong>Logs</Strong> in the Sendscape
          dashboard.
        </Step>
      </Steps>
      <Callout type="note">
        The sender email must be on a domain you have verified in Sendscape. Mail from any other domain is rejected.
      </Callout>

      <H2 id="rate-limits">Rate limits</H2>
      <P>
        Supabase applies its own per-project rate limit to auth emails. Once custom SMTP is on, check and raise it in
        the project&apos;s rate-limit settings. On the Sendscape side the limit is your plan&apos;s daily and monthly
        quota - see <DocLink to="quotas">Limits and plans</DocLink>.
      </P>

      <H2 id="edge-functions">Your own emails from Edge Functions</H2>
      <P>
        For emails your app sends itself, call the Sendscape HTTP API with <Code>fetch()</Code> from an Edge Function,
        keeping the API key in the function&apos;s secrets. The request is the same as in the{' '}
        <DocLink to="send-with-nodejs">Node.js quickstart</DocLink>.
      </P>

      <H2 id="troubleshooting">Troubleshooting</H2>
      <UL>
        <li>
          <Strong>Auth emails still come from Supabase</Strong> - make sure custom SMTP is switched on and saved.
        </li>
        <li>
          <Strong>Nothing arrives</Strong> - look the email up in your Sendscape logs and check its status. See{' '}
          <DocLink to="email-not-arriving">Why didn&apos;t my email arrive?</DocLink>
        </li>
        <li>
          <Strong>Authentication errors</Strong> - see <DocLink to="smtp-errors">SMTP errors</DocLink>.
        </li>
      </UL>
    </>
  )
}
