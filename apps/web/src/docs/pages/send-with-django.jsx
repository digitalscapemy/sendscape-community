import { Code2, Paperclip, Webhook } from 'lucide-react'
import { PUBLIC_API_URL, SMTP_HOST } from '../../lib/snippets'
import { Callout, Card, CardGroup, Code, DocLink, H2, P, Snippet, Strong, UL } from '../ui'

export default function SendWithDjango({ fromDomain, smtpUsername }) {
  const from = `Acme <hello@${fromDomain}>`

  const settings = `import os

EMAIL_BACKEND = "django.core.mail.backends.smtp.EmailBackend"
EMAIL_HOST = "${SMTP_HOST}"
EMAIL_PORT = 587
EMAIL_USE_TLS = True  # STARTTLS on port 587
EMAIL_HOST_USER = os.environ["SENDSCAPE_SMTP_USER"]
EMAIL_HOST_PASSWORD = os.environ["SENDSCAPE_SMTP_PASS"]
DEFAULT_FROM_EMAIL = "${from}"
SERVER_EMAIL = DEFAULT_FROM_EMAIL`

  const env = `export SENDSCAPE_SMTP_USER=${smtpUsername}
export SENDSCAPE_SMTP_PASS=YOUR_SMTP_PASSWORD`

  const shell = `from django.core.mail import send_mail

send_mail("Hello from Django", "It works!", None, ["recipient@example.com"])`

  const html = `from django.core.mail import EmailMultiAlternatives

msg = EmailMultiAlternatives(
    subject="Your receipt",
    body="Thanks for your order.",
    to=["recipient@example.com"],
)
msg.attach_alternative("<p>Thanks for your order.</p>", "text/html")
msg.send()`

  const api = `import os
import requests

res = requests.post(
    "${PUBLIC_API_URL}/v1/emails",
    headers={"Authorization": f"Bearer {os.environ['SENDSCAPE_API_KEY']}"},
    json={
        "from": "${from}",
        "to": ["recipient@example.com"],
        "subject": "Your receipt",
        "html": "<p>Thanks for your order.</p>",
    },
    timeout=10,
)
res.raise_for_status()
email_id = res.json()["id"]`

  return (
    <>
      <H2 id="prerequisites">Prerequisites</H2>
      <UL>
        <li>
          A <DocLink to="verify-domain">verified domain</DocLink> to send from.
        </li>
        <li>
          An SMTP credential from <Strong>Developers &gt; SMTP</Strong> - the password is shown once.
        </li>
      </UL>

      <H2 id="configure-the-email-backend">Configure the email backend</H2>
      <P>
        Django&apos;s built-in SMTP backend works with the relay as-is. Add these settings and keep the credential in
        environment variables:
      </P>
      <Snippet
        tabs={[
          { label: 'settings.py', code: settings },
          { label: 'Shell', code: env },
        ]}
      />
      <Callout type="note">
        Use <Code>EMAIL_USE_TLS</Code>, not <Code>EMAIL_USE_SSL</Code> - port 587 starts in plain text and upgrades with
        STARTTLS.
      </Callout>

      <H2 id="send-an-email">Send an email</H2>
      <P>
        Test from <Code>python manage.py shell</Code>. Passing <Code>None</Code> as the sender uses{' '}
        <Code>DEFAULT_FROM_EMAIL</Code>.
      </P>
      <Snippet code={shell} label="manage.py shell" />
      <P>
        For an HTML body with a plain-text fallback, use <Code>EmailMultiAlternatives</Code>:
      </P>
      <Snippet code={html} label="Python" />
      <P>
        Password resets, admin error emails and anything else that goes through Django&apos;s mail framework now send
        through Sendscape too - as long as <Code>DEFAULT_FROM_EMAIL</Code> is on a verified domain.
      </P>

      <H2 id="send-with-the-api">Send with the API</H2>
      <P>
        Need the email&apos;s <Code>id</Code> back for your own records? Call <Code>POST /v1/emails</Code> with an{' '}
        <DocLink to="api-keys">API key</DocLink> instead. More on this in{' '}
        <DocLink to="send-with-python">Send emails with Python</DocLink>.
      </P>
      <Snippet code={api} label="Python" />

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
