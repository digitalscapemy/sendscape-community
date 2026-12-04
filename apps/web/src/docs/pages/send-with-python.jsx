import { Code2, Paperclip, Webhook } from 'lucide-react'
import { PUBLIC_API_URL, SMTP_HOST } from '../../lib/snippets'
import { Card, CardGroup, Code, DocLink, H2, P, Snippet, Strong, UL } from '../ui'

export default function SendWithPython({ fromDomain, smtpUsername }) {
  const endpoint = `${PUBLIC_API_URL}/v1/emails`
  const from = `Acme <hello@${fromDomain}>`

  const requestsCode = `import os
import requests

res = requests.post(
    "${endpoint}",
    headers={"Authorization": f"Bearer {os.environ['SENDSCAPE_API_KEY']}"},
    json={
        "from": "${from}",
        "to": ["recipient@example.com"],
        "subject": "Hello from Python",
        "html": "<p>It works!</p>",
        "text": "It works!",
    },
    timeout=10,
)

if res.status_code != 202:
    raise RuntimeError(f"Send failed ({res.status_code}): {res.json().get('message')}")

print("accepted as", res.json()["id"])`

  const urllibCode = `import json
import os
import urllib.request

req = urllib.request.Request(
    "${endpoint}",
    method="POST",
    headers={
        "Authorization": f"Bearer {os.environ['SENDSCAPE_API_KEY']}",
        "Content-Type": "application/json",
    },
    data=json.dumps({
        "from": "${from}",
        "to": ["recipient@example.com"],
        "subject": "Hello from Python",
        "html": "<p>It works!</p>",
    }).encode(),
)

# raises urllib.error.HTTPError on 4xx / 5xx
with urllib.request.urlopen(req, timeout=10) as res:
    print("accepted as", json.load(res)["id"])`

  const smtpCode = `import os
import smtplib
from email.message import EmailMessage

msg = EmailMessage()
msg["From"] = "${from}"
msg["To"] = "recipient@example.com"
msg["Subject"] = "Hello from Python"
msg.set_content("It works!")
msg.add_alternative("<p>It works!</p>", subtype="html")

with smtplib.SMTP("${SMTP_HOST}", 587) as smtp:
    smtp.starttls()
    smtp.login(os.environ["SENDSCAPE_SMTP_USER"], os.environ["SENDSCAPE_SMTP_PASS"])
    smtp.send_message(msg)`

  const smtpEnv = `export SENDSCAPE_SMTP_USER=${smtpUsername}
export SENDSCAPE_SMTP_PASS=YOUR_SMTP_PASSWORD`

  return (
    <>
      <H2 id="prerequisites">Prerequisites</H2>
      <UL>
        <li>
          A <DocLink to="verify-domain">verified domain</DocLink> to send from.
        </li>
        <li>
          An <DocLink to="api-keys">API key</DocLink> in <Code>SENDSCAPE_API_KEY</Code> - or, for smtplib, an SMTP
          credential from <Strong>Developers &gt; SMTP</Strong>.
        </li>
        <li>Python 3.8 or later.</li>
      </UL>

      <H2 id="send-with-the-api">Send with the API</H2>
      <P>
        Post JSON to <Code>/v1/emails</Code>. With <Code>requests</Code> (<Code>pip install requests</Code>) it is one
        call; the standard library&apos;s <Code>urllib</Code> works too if you would rather add no dependency.
      </P>
      <Snippet
        tabs={[
          { label: 'requests', code: requestsCode },
          { label: 'urllib', code: urllibCode },
        ]}
      />
      <P>
        A <Code>202</Code> carries the email&apos;s <Code>id</Code>. Error bodies include a <Code>message</Code> - see{' '}
        <DocLink to="api-errors">Errors</DocLink> for the codes.
      </P>

      <H2 id="send-with-smtplib">Send with smtplib over SMTP</H2>
      <P>
        The standard library can also send through the relay: connect on port 587, upgrade with STARTTLS, then log in
        with your SMTP credential.
      </P>
      <Snippet
        tabs={[
          { label: 'send.py', code: smtpCode },
          { label: 'Shell', code: smtpEnv },
        ]}
      />
      <P>
        Using Django? Its email backend does this for you - see{' '}
        <DocLink to="send-with-django">Send emails with Django</DocLink>.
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
