import { Code2, Paperclip, Webhook } from 'lucide-react'
import { PUBLIC_API_URL, SMTP_HOST } from '../../lib/snippets'
import { Card, CardGroup, Code, DocLink, H2, P, Snippet, Strong, UL } from '../ui'

export default function SendWithRails({ fromDomain, smtpUsername }) {
  const from = `Acme <hello@${fromDomain}>`

  const config = `config.action_mailer.delivery_method = :smtp
config.action_mailer.smtp_settings = {
  address: "${SMTP_HOST}",
  port: 587,
  user_name: ENV["SENDSCAPE_SMTP_USER"],
  password: ENV["SENDSCAPE_SMTP_PASS"],
  authentication: :plain,
  enable_starttls_auto: true
}`

  const env = `export SENDSCAPE_SMTP_USER=${smtpUsername}
export SENDSCAPE_SMTP_PASS=YOUR_SMTP_PASSWORD`

  const appMailer = `class ApplicationMailer < ActionMailer::Base
  default from: "${from}"
  layout "mailer"
end`

  const mailer = `# app/mailers/welcome_mailer.rb
class WelcomeMailer < ApplicationMailer
  def welcome(user)
    @user = user
    mail(to: user.email, subject: "Welcome to Acme")
  end
end

# anywhere in your app
WelcomeMailer.welcome(user).deliver_later`

  const api = `require "net/http"
require "json"

uri = URI("${PUBLIC_API_URL}/v1/emails")
req = Net::HTTP::Post.new(uri,
  "Authorization" => "Bearer #{ENV.fetch("SENDSCAPE_API_KEY")}",
  "Content-Type" => "application/json")
req.body = {
  from: "${from}",
  to: ["recipient@example.com"],
  subject: "Hello from Ruby",
  html: "<p>It works!</p>"
}.to_json

res = Net::HTTP.start(uri.hostname, uri.port, use_ssl: true) { |http| http.request(req) }
body = JSON.parse(res.body)
raise "Send failed (#{res.code}): #{body["message"]}" unless res.code == "202"

puts "accepted as #{body["id"]}"`

  return (
    <>
      <H2 id="prerequisites">Prerequisites</H2>
      <UL>
        <li>
          A <DocLink to="verify-domain">verified domain</DocLink> to send from.
        </li>
        <li>
          An SMTP credential from <Strong>Developers &gt; SMTP</Strong> - the password is shown once. Store it in
          environment variables or Rails credentials.
        </li>
      </UL>

      <H2 id="configure-action-mailer">Configure Action Mailer</H2>
      <P>
        Action Mailer&apos;s standard SMTP delivery method works with the relay. Add this to{' '}
        <Code>config/environments/production.rb</Code> (and <Code>development.rb</Code> if you want to send real mail
        locally):
      </P>
      <Snippet
        tabs={[
          { label: 'production.rb', code: config },
          { label: 'Shell', code: env },
        ]}
      />
      <P>
        Then set a default sender on a verified domain:
      </P>
      <Snippet code={appMailer} label="app/mailers/application_mailer.rb" />

      <H2 id="send-an-email">Send an email</H2>
      <P>
        Every mailer now delivers through Sendscape, with <Code>deliver_now</Code> or with{' '}
        <Code>deliver_later</Code> from Active Job.
      </P>
      <Snippet code={mailer} label="Ruby" />

      <H2 id="send-with-the-api">Send with the API</H2>
      <P>
        Outside Action Mailer - a script, a job, or when you want the email&apos;s <Code>id</Code> back - call{' '}
        <Code>POST /v1/emails</Code> with Ruby&apos;s built-in <Code>Net::HTTP</Code> and an{' '}
        <DocLink to="api-keys">API key</DocLink>.
      </P>
      <Snippet code={api} label="Ruby" />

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
