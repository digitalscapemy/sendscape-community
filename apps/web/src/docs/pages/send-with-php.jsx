import { Code2, Paperclip, Webhook } from 'lucide-react'
import { PUBLIC_API_URL, SMTP_HOST } from '../../lib/snippets'
import { Card, CardGroup, Code, DocLink, H2, P, Snippet, Strong, UL } from '../ui'

export default function SendWithPhp({ fromDomain, smtpUsername }) {
  const curlCode = `<?php

$ch = curl_init('${PUBLIC_API_URL}/v1/emails');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('SENDSCAPE_API_KEY'),
        'Content-Type: application/json',
    ],
    CURLOPT_POSTFIELDS => json_encode([
        'from' => 'Acme <hello@${fromDomain}>',
        'to' => ['recipient@example.com'],
        'subject' => 'Hello from PHP',
        'html' => '<p>It works!</p>',
        'text' => 'It works!',
    ]),
]);

$body = json_decode(curl_exec($ch), true);
$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

if ($status !== 202) {
    throw new RuntimeException("Send failed ($status): " . ($body['message'] ?? 'no response'));
}

echo "Accepted as {$body['id']}\\n";`

  const phpmailerCode = `<?php

require 'vendor/autoload.php';

use PHPMailer\\PHPMailer\\PHPMailer;

$mail = new PHPMailer(true); // throw on errors
$mail->isSMTP();
$mail->Host = '${SMTP_HOST}';
$mail->Port = 587;
$mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
$mail->SMTPAuth = true;
$mail->Username = getenv('SENDSCAPE_SMTP_USER'); // ${smtpUsername}
$mail->Password = getenv('SENDSCAPE_SMTP_PASS');

$mail->setFrom('hello@${fromDomain}', 'Acme');
$mail->addAddress('recipient@example.com');
$mail->Subject = 'Hello from PHP';
$mail->isHTML(true);
$mail->Body = '<p>It works!</p>';
$mail->AltBody = 'It works!';
$mail->send();`

  return (
    <>
      <H2 id="prerequisites">Prerequisites</H2>
      <UL>
        <li>
          A <DocLink to="verify-domain">verified domain</DocLink> to send from.
        </li>
        <li>
          An <DocLink to="api-keys">API key</DocLink> in <Code>SENDSCAPE_API_KEY</Code> - or, for PHPMailer, an SMTP
          credential from <Strong>Developers &gt; SMTP</Strong>.
        </li>
        <li>
          PHP with the <Code>curl</Code> extension, which most installs include.
        </li>
      </UL>

      <H2 id="send-with-curl">Send with cURL</H2>
      <P>
        One <Code>POST</Code> to <Code>/v1/emails</Code> with a JSON body. A <Code>202</Code> means the message was
        accepted; anything else carries a <Code>message</Code> explaining why - see{' '}
        <DocLink to="api-errors">Errors</DocLink>.
      </P>
      <Snippet code={curlCode} label="send.php" />

      <H2 id="send-with-phpmailer">Send with PHPMailer over SMTP</H2>
      <P>
        Prefer SMTP, or already use PHPMailer? Install it with <Code>composer require phpmailer/phpmailer</Code> and point
        it at the relay on port 587 with STARTTLS.
      </P>
      <Snippet code={phpmailerCode} label="send.php" />
      <P>
        PHP&apos;s built-in <Code>mail()</Code> cannot log in to a relay, so use PHPMailer, Symfony Mailer or the API
        instead. On Laravel, follow <DocLink to="send-with-laravel">Send emails with Laravel</DocLink>.
      </P>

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
