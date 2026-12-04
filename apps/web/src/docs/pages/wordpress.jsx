import { SMTP_HOST } from '../../lib/snippets'
import { Callout, Code, DocLink, H2, P, Snippet, Step, Steps, Strong, UL } from '../ui'

export default function WordPress({ fromDomain, smtpUsername }) {
  const settings = `Mailer:            Other SMTP
SMTP host:         ${SMTP_HOST}
Encryption:        TLS (STARTTLS)
SMTP port:         587
Authentication:    On
Username:          ${smtpUsername}
Password:          YOUR_SMTP_PASSWORD
From email:        hello@${fromDomain}
Force from email:  On`

  return (
    <>
      <P>
        WordPress sends mail through <Code>wp_mail()</Code>, which by default hands it to the web server and often
        lands in spam. An SMTP plugin routes it through the Sendscape relay instead - password resets, contact-form
        notifications and WooCommerce order emails included - with no code changes.
      </P>

      <H2 id="setup">Set it up</H2>
      <Steps>
        <Step title="Verify your domain">
          Add your domain under <Strong>Domains</Strong> in the dashboard and publish the DNS records it shows. You can
          only send from a verified domain. See <DocLink to="verify-domain">Verify a domain</DocLink>.
        </Step>
        <Step title="Create an SMTP credential">
          Go to <Strong>Developers</Strong>, then <Strong>SMTP</Strong>, and create a credential. Copy the username and
          password straight away - the password is shown once.
        </Step>
        <Step title="Install an SMTP plugin">
          Any plugin with a generic SMTP option works, such as WP Mail SMTP or FluentSMTP. Sendscape does not need a
          dedicated plugin. Choose the generic <Strong>Other SMTP</Strong> mailer and enter the settings below.
          <Snippet code={settings} label="SMTP plugin settings" />
        </Step>
        <Step title="Send a test email">
          Use the plugin&apos;s test-email screen to send yourself a message, then find it under <Strong>Logs</Strong>{' '}
          in the Sendscape dashboard. See <DocLink to="send-logs">Email logs</DocLink>.
        </Step>
      </Steps>

      <H2 id="from-address">The from address</H2>
      <P>
        The from email must be on a domain you have verified in Sendscape (or a subdomain of one). Mail from any other
        domain is rejected. Turn on the plugin&apos;s <Strong>force from email</Strong> setting so every plugin and
        theme sends from your verified address instead of its own default, such as{' '}
        <Code>wordpress@yoursite.com</Code>.
      </P>

      <H2 id="woocommerce">WooCommerce</H2>
      <P>
        WooCommerce sends its order, invoice and account emails through <Code>wp_mail()</Code>, so once the SMTP plugin
        points at Sendscape they all go through it and appear in your email log.
      </P>

      <H2 id="troubleshooting">Troubleshooting</H2>
      <UL>
        <li>
          <Strong>Authentication failed (535)</Strong> - the username or password is wrong. Create a new credential if
          you did not save the password.
        </li>
        <li>
          <Strong>Connection timed out</Strong> - use port 587 with TLS/STARTTLS. Some hosts block outgoing SMTP
          entirely; ask yours to allow port 587.
        </li>
        <li>
          <Strong>Test sent, but nothing arrives</Strong> - check the email log for its status.
        </li>
      </UL>
      <Callout type="tip">
        More fixes are on <DocLink to="smtp-errors">SMTP errors</DocLink> and{' '}
        <DocLink to="email-not-arriving">Why didn&apos;t my email arrive?</DocLink>
      </Callout>
    </>
  )
}
