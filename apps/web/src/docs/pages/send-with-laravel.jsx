import { Code2, Paperclip, Webhook } from 'lucide-react'
import { PUBLIC_API_URL, SMTP_HOST } from '../../lib/snippets'
import { Callout, Card, CardGroup, Code, DocLink, H2, H3, P, Snippet, Strong, UL } from '../ui'

export default function SendWithLaravel({ fromDomain, smtpUsername }) {
  const env = `MAIL_MAILER=smtp
MAIL_HOST=${SMTP_HOST}
MAIL_PORT=587
MAIL_USERNAME=${smtpUsername}
MAIL_PASSWORD=YOUR_SMTP_PASSWORD
MAIL_FROM_ADDRESS=hello@${fromDomain}
MAIL_FROM_NAME="\${APP_NAME}"`

  const tinker = `use Illuminate\\Support\\Facades\\Mail;

Mail::raw('It works!', function ($message) {
    $message->to('recipient@example.com')->subject('Hello from Laravel');
});`

  const mailable = `use App\\Mail\\OrderShipped;
use Illuminate\\Support\\Facades\\Mail;

Mail::to($order->customer_email)->send(new OrderShipped($order));

// or from a queue worker
Mail::to($order->customer_email)->queue(new OrderShipped($order));`

  const services = `// config/services.php
'sendscape' => [
    'key' => env('SENDSCAPE_API_KEY'),
],`

  const http = `use Illuminate\\Support\\Facades\\Http;

$response = Http::withToken(config('services.sendscape.key'))
    ->post('${PUBLIC_API_URL}/v1/emails', [
        'from' => 'Acme <hello@${fromDomain}>',
        'to' => ['recipient@example.com'],
        'subject' => 'Hello from Laravel',
        'html' => '<p>It works!</p>',
    ])
    ->throw(); // throws on 4xx / 5xx

$id = $response->json('id');`

  return (
    <>
      <H2 id="prerequisites">Prerequisites</H2>
      <UL>
        <li>
          A <DocLink to="verify-domain">verified domain</DocLink> to send from.
        </li>
        <li>
          An SMTP credential from <Strong>Developers &gt; SMTP</Strong> - the password is shown once. For the HTTP API,
          an <DocLink to="api-keys">API key</DocLink> instead.
        </li>
      </UL>

      <H2 id="configure-laravel-mail">Configure Laravel Mail</H2>
      <P>
        Laravel&apos;s built-in SMTP mailer works with the relay as-is, so there is no package to install. Set these
        values in <Code>.env</Code>:
      </P>
      <Snippet code={env} label=".env" />
      <P>
        Port 587 upgrades to TLS with STARTTLS automatically. On Laravel 10 and earlier, also set{' '}
        <Code>MAIL_ENCRYPTION=tls</Code>. If you cache config, run <Code>php artisan config:clear</Code> and restart
        your queue workers so they pick up the new mailer.
      </P>

      <H2 id="send-an-email">Send an email</H2>
      <P>
        Send a quick test from <Code>php artisan tinker</Code>:
      </P>
      <Snippet code={tinker} label="tinker" />
      <P>
        From then on every mailable, notification and queued mail goes through Sendscape with no code changes:
      </P>
      <Snippet code={mailable} label="PHP" />

      <Callout type="note">
        The <Code>from</Code> address of every mailable must be on a verified domain. Sends from any other domain are
        refused with <Code>domain_not_verified</Code>.
      </Callout>

      <H2 id="send-with-the-http-api">Send with the HTTP API</H2>
      <P>
        Call <Code>POST /v1/emails</Code> with Laravel&apos;s HTTP client when you want the email&apos;s{' '}
        <Code>id</Code> back right away, plus machine-readable <DocLink to="api-errors">error codes</DocLink>.
      </P>
      <H3 id="add-the-key">Add the key</H3>
      <P>
        Put <Code>SENDSCAPE_API_KEY=ss_...</Code> in <Code>.env</Code> and register it:
      </P>
      <Snippet code={services} label="config/services.php" />
      <H3 id="send-the-request">Send the request</H3>
      <Snippet code={http} label="PHP" />

      <H2 id="next-steps">Next steps</H2>
      <CardGroup cols={3}>
        <Card title="Attachments" to="attachments" icon={Paperclip}>
          Files and inline images.
        </Card>
        <Card title="Webhooks" to="webhooks" icon={Webhook}>
          Delivery events, signed.
        </Card>
        <Card title="Send email" to="api-send-email" icon={Code2}>
          Every request field.
        </Card>
      </CardGroup>
    </>
  )
}
