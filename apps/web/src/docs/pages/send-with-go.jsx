import { Code2, Paperclip, Webhook } from 'lucide-react'
import { PUBLIC_API_URL, SMTP_HOST } from '../../lib/snippets'
import { Card, CardGroup, Code, DocLink, H2, P, Snippet, Strong, UL } from '../ui'

export default function SendWithGo({ fromDomain, smtpUsername }) {
  const httpCode = `package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"log"
	"net/http"
	"os"
)

func main() {
	payload, _ := json.Marshal(map[string]any{
		"from":    "Acme <hello@${fromDomain}>",
		"to":      []string{"recipient@example.com"},
		"subject": "Hello from Go",
		"html":    "<p>It works!</p>",
		"text":    "It works!",
	})

	req, _ := http.NewRequest("POST", "${PUBLIC_API_URL}/v1/emails", bytes.NewReader(payload))
	req.Header.Set("Authorization", "Bearer "+os.Getenv("SENDSCAPE_API_KEY"))
	req.Header.Set("Content-Type", "application/json")

	res, err := http.DefaultClient.Do(req)
	if err != nil {
		log.Fatal(err)
	}
	defer res.Body.Close()

	var body struct {
		ID      int64  \`json:"id"\`
		Message string \`json:"message"\`
	}
	json.NewDecoder(res.Body).Decode(&body)

	if res.StatusCode != http.StatusAccepted {
		log.Fatalf("send failed (%d): %s", res.StatusCode, body.Message)
	}
	fmt.Println("accepted as", body.ID)
}`

  const smtpCode = `package main

import (
	"log"
	"net/smtp"
	"os"
)

func main() {
	host := "${SMTP_HOST}"
	auth := smtp.PlainAuth("", os.Getenv("SENDSCAPE_SMTP_USER"), os.Getenv("SENDSCAPE_SMTP_PASS"), host)

	msg := []byte("From: Acme <hello@${fromDomain}>\\r\\n" +
		"To: recipient@example.com\\r\\n" +
		"Subject: Hello from Go\\r\\n" +
		"MIME-Version: 1.0\\r\\n" +
		"Content-Type: text/html; charset=UTF-8\\r\\n" +
		"\\r\\n" +
		"<p>It works!</p>\\r\\n")

	// SendMail upgrades the connection with STARTTLS before authenticating.
	err := smtp.SendMail(host+":587", auth, "hello@${fromDomain}", []string{"recipient@example.com"}, msg)
	if err != nil {
		log.Fatal(err)
	}
}`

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
          An <DocLink to="api-keys">API key</DocLink> in <Code>SENDSCAPE_API_KEY</Code> - or, for{' '}
          <Code>net/smtp</Code>, an SMTP credential from <Strong>Developers &gt; SMTP</Strong>.
        </li>
        <li>Go 1.18 or later.</li>
      </UL>

      <H2 id="send-with-net-http">Send with net/http</H2>
      <P>
        Marshal the message to JSON and <Code>POST</Code> it to <Code>/v1/emails</Code>. A <Code>202 Accepted</Code>{' '}
        returns the email&apos;s <Code>id</Code>; any other status carries a <Code>message</Code> - see{' '}
        <DocLink to="api-errors">Errors</DocLink>.
      </P>
      <Snippet code={httpCode} label="main.go" />

      <H2 id="send-with-net-smtp">Send with net/smtp</H2>
      <P>
        The standard library can send through the relay too. <Code>smtp.SendMail</Code> connects on port 587, upgrades
        with STARTTLS and logs in with your SMTP credential. You build the message headers yourself, so for
        attachments or multipart bodies a MIME library - or the API - is easier.
      </P>
      <Snippet
        tabs={[
          { label: 'main.go', code: smtpCode },
          { label: 'Shell', code: smtpEnv },
        ]}
      />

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
