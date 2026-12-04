import { Link } from 'react-router-dom'
import { smtpSnippets } from '../../lib/snippets'
import { SMTP_SETTINGS } from '../../lib/docsData'
import { DocLink, DocTable, H2, P, Snippet, Strong, UL } from '../ui'

export default function Smtp({ smtpUsername }) {
  return (
    <>
      <P>
        Anything that speaks SMTP - Laravel, WordPress, legacy apps, IoT devices - can send through Sendscape without
        code changes. Create a credential on the{' '}
        <Link to="/user/smtp" className="text-accent hover:underline">SMTP Credentials</Link> page and plug in these
        settings:
      </P>
      <DocTable {...SMTP_SETTINGS} />
      <P className="mt-3">
        SMTP goes through the same pipeline as the HTTP API: the from domain must be verified, suppressed recipients
        are rejected, and sends count against the same quota.
      </P>
      <Snippet tabs={smtpSnippets({ username: smtpUsername })} />

      <H2 id="port-and-encryption">Port and encryption</H2>
      <P>
        Connect on port <Strong>587</Strong> and upgrade the connection with <Strong>STARTTLS</Strong>. In most mail
        libraries and plugins that setting is called <Strong>TLS</Strong> or <Strong>STARTTLS</Strong>; choosing{' '}
        <Strong>SSL</Strong> or implicit TLS is meant for port 465 and makes the handshake hang or fail.
      </P>

      <H2 id="credentials">Credentials</H2>
      <UL>
        <li>Each SMTP credential has its own username (starting with ss_) and password.</li>
        <li>The password is shown once, when you create the credential - store it in your secret manager or .env.</li>
        <li>One credential sends for every verified domain on the account; the from address picks the domain.</li>
        <li>Delete a credential on the SMTP Credentials page to cut off an app without touching the others.</li>
      </UL>

      <H2 id="smtp-or-api">SMTP or the HTTP API?</H2>
      <P>
        Use SMTP when the software already has an SMTP setting - a CMS, a framework mailer, a no-code tool - so the
        switch is configuration only. Use the <DocLink to="http-api">HTTP API</DocLink> when you write the sending code
        yourself: you get the message ID back in the response, can send{' '}
        <DocLink to="batch-sending">batches of up to 100</DocLink> in one call, and can retry safely with an{' '}
        <DocLink to="api-idempotency">Idempotency-Key</DocLink>.
      </P>

      <H2 id="step-by-step">Step-by-step setups</H2>
      <P>Copy-paste SMTP settings for the tools people use most:</P>
      <UL>
        <li>
          <Link to="/guides/wordpress" className="text-accent hover:underline">WordPress and WooCommerce</Link>,{' '}
          <Link to="/guides/laravel" className="text-accent hover:underline">Laravel</Link>,{' '}
          <Link to="/guides/django" className="text-accent hover:underline">Django</Link> and{' '}
          <Link to="/guides/rails" className="text-accent hover:underline">Rails</Link>
        </li>
        <li>
          <Link to="/guides/supabase" className="text-accent hover:underline">Supabase Auth</Link>,{' '}
          <Link to="/guides/ghost" className="text-accent hover:underline">Ghost</Link> and{' '}
          <Link to="/guides/odoo" className="text-accent hover:underline">Odoo</Link>
        </li>
        <li>
          <DocLink to="n8n">n8n workflows</DocLink>
        </li>
      </UL>

      <H2 id="troubleshooting">Troubleshooting</H2>
      <P>
        A 535 reply means the username or password is wrong; a hanging connection usually means SSL was chosen instead
        of STARTTLS, or the host blocks outbound port 587. Every reply code and its fix is in{' '}
        <DocLink to="smtp-errors">SMTP errors</DocLink>, and accepted messages show up in the{' '}
        <DocLink to="send-logs">send log</DocLink> with their delivery status. For an overview of the relay itself,
        see the <Link to="/smtp-relay" className="text-accent hover:underline">Sendscape SMTP relay</Link> page.
      </P>
    </>
  )
}
