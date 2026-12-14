import { Callout, Code, DocLink, DocTable, H2, H3, P, Snippet, Strong, UL } from '../ui'
import { PUBLIC_API_URL, SANDBOX_DOMAIN } from '../../lib/snippets'

const SEND_EVENT = `curl -X POST ${PUBLIC_API_URL}/v1/events/send \\
  -H "Authorization: Bearer $SENDSCAPE_API_KEY" \\
  -H "Content-Type: application/json" \\
  -d '{
    "event": "user.created",
    "email": "jane@example.com",
    "payload": { "plan": "pro", "company": "Acme" }
  }'`

const SEND_EVENT_RESPONSE = `{ "object": "event", "event": "user.created" }`

const CREATE = `curl -X POST ${PUBLIC_API_URL}/v1/automations \\
  -H "Authorization: Bearer $SENDSCAPE_API_KEY" \\
  -H "Content-Type: application/json" \\
  -d '{
    "name": "Welcome series",
    "status": "enabled",
    "steps": [
      { "key": "start", "type": "trigger", "config": { "event_name": "user.created" } },
      { "key": "welcome", "type": "send_email", "config": {
          "from": "hello@yourdomain.com",
          "subject": "Welcome, {{contact.first_name|there}}",
          "html": "<p>Your {{event.plan}} plan is ready.</p>" } },
      { "key": "wait", "type": "delay", "config": { "duration": "2 days" } },
      { "key": "is_pro", "type": "condition", "config": {
          "type": "rule", "field": "event.plan", "operator": "eq", "value": "pro" } },
      { "key": "pro_tips", "type": "send_email", "config": {
          "from": "hello@yourdomain.com", "subject": "Pro tips", "html": "<p>...</p>" } }
    ],
    "connections": [
      { "from": "start", "to": "welcome" },
      { "from": "welcome", "to": "wait" },
      { "from": "wait", "to": "is_pro" },
      { "from": "is_pro", "to": "pro_tips", "type": "condition_met" }
    ]
  }'`

const STEPS = {
  head: ['Type', 'Config', 'Leaves by'],
  rows: [
    ['trigger', 'event_name', 'default'],
    ['send_email', 'from, from_name?, reply_to?, subject, html', 'default'],
    ['delay', 'duration - "30 minutes", "1 hour", "3 days" (max 30 days)', 'default'],
    ['wait_for_event', 'event_name, timeout?, filter_rule?', 'event_received, timeout'],
    ['condition', 'type rule | and | or, field, operator, value (or rules)', 'condition_met, condition_not_met'],
    ['contact_update', 'first_name?, last_name?, properties?, unsubscribed?: true', 'default'],
    ['add_to_group / remove_from_group', 'group_id', 'default'],
    ['contact_delete', '{} - ends the run', '-'],
    ['webhook', 'url, secret?, headers?', 'default'],
  ],
}

const OPERATORS = {
  head: ['Operator', 'Meaning'],
  rows: [
    ['eq / neq', 'equals / does not equal'],
    ['gt / gte / lt / lte', 'numbers, or dates compared as dates'],
    ['contains', 'text contains, or a list includes'],
    ['starts_with / ends_with', 'text starts or ends with'],
    ['exists / is_empty', 'no value needed'],
  ],
}

const RUN_STATUSES = {
  head: ['Status', 'Meaning'],
  rows: [
    ['running', 'executing steps'],
    ['waiting', 'parked on a delay or a wait for event'],
    ['completed', 'reached the end of its path'],
    ['failed', 'a step failed (for example a webhook answered 500); later steps did not run'],
    ['cancelled', 'cancelled from the dashboard or the API'],
  ],
}

export default function Automations() {
  return (
    <>
      <P>
        An automation is a flow of steps that runs for one contact each time your app sends an{' '}
        <Strong>event</Strong> - a signup, a purchase, a trial starting. Build it on the canvas under{' '}
        <Strong>Automations</Strong>, or with the API. Each event that matches the trigger starts a{' '}
        <Strong>run</Strong>, and every run shows the path it took.
      </P>

      <H2 id="events">Send an event</H2>
      <P>
        Identify the contact by <Code>email</Code> or <Code>contact_id</Code> (not both). An email that is not a
        contact yet becomes one, within your plan&apos;s contact limit. The <Code>payload</Code> is yours: steps read
        it as <Code>event.*</Code>.
      </P>
      <Snippet code={SEND_EVENT} label="POST /v1/events/send" />
      <Snippet code={SEND_EVENT_RESPONSE} label="202 Accepted" />
      <P>
        A sending-only API key may send events, but a key bound to one domain may not (
        <Code>403 key_domain_bound</Code>): the automation an event starts can send from any of your domains. Defining an event under <Strong>Automations → Events</Strong> is
        optional; a definition with a schema (<Code>string</Code>, <Code>number</Code>, <Code>boolean</Code>,{' '}
        <Code>date</Code>) makes a payload of the wrong type fail with a 422 and gives the canvas field suggestions.
      </P>
      <H3 id="built-in-events">Built-in events</H3>
      <UL>
        <li>
          <Code>sendscape:contact.created</Code> - a contact was added (dashboard, CSV import or an event).
        </li>
        <li>
          <Code>sendscape:email.opened</Code> and <Code>sendscape:email.clicked</Code> - needs open or click tracking
          on the sending domain.
        </li>
      </UL>

      <H2 id="steps">Steps</H2>
      <DocTable {...STEPS} />
      <P>
        Steps are joined by connections <Code>{'{from, to, type}'}</Code>. A condition leaves by{' '}
        <Code>condition_met</Code> and <Code>condition_not_met</Code>; a wait for event by <Code>event_received</Code>{' '}
        and <Code>timeout</Code>. A branch with nothing connected simply ends the run.
      </P>

      <H3 id="variables">Variables</H3>
      <P>
        In a subject or body, <Code>{'{{event.plan}}'}</Code> reads the trigger payload,{' '}
        <Code>{'{{contact.first_name}}'}</Code> the contact and <Code>{'{{wait_events.order.paid.amount}}'}</Code> an
        event a wait step received. Add a fallback after a pipe: <Code>{'{{event.plan|free}}'}</Code>. The broadcast
        tags such as <Code>{'{{first_name|there}}'}</Code> work too, and an unsubscribe link is always added.
      </P>

      <H3 id="conditions">Conditions</H3>
      <P>
        A rule compares a <Code>field</Code> - <Code>event.*</Code>, <Code>contact.*</Code> (custom properties
        included, so <Code>contact.plan</Code> works) or <Code>wait_events.*</Code> - to a value, or to another field
        with <Code>{'{"var": "event.order_id"}'}</Code>. Combine rules with <Code>and</Code> / <Code>or</Code>. A field
        that does not exist never matches.
      </P>
      <DocTable {...OPERATORS} />

      <H3 id="wait-for-event">Wait for event</H3>
      <P>
        Pauses until the same contact sends the named event, or the timeout passes (30 days at most). A{' '}
        <Code>filter_rule</Code> compares the incoming event (<Code>event.*</Code>) to the one that started the run -
        for example only resume for an <Code>order.paid</Code> whose <Code>order_id</Code> equals{' '}
        <Code>{'{"var": "event.order_id"}'}</Code>.
      </P>

      <H2 id="sending">How automation email is sent</H2>
      <UL>
        <li>
          It is marketing email: it counts toward the free plan&apos;s monthly marketing send cap, carries one-click
          unsubscribe headers and a footer link.
        </li>
        <li>Unsubscribed or suppressed contacts skip send steps; delays, conditions and updates still run.</li>
        <li>The sender must be on one of your verified domains.</li>
        <li>
          To test without a real inbox, run it for <Code>{`delivered@${SANDBOX_DOMAIN}`}</Code> - the{' '}
          <Strong>Test</Strong> button on the canvas does exactly that.
        </li>
      </UL>

      <H2 id="runs">Runs</H2>
      <DocTable {...RUN_STATUSES} />
      <P>
        Editing an automation never moves a run that already started - it finishes on the version it began with.{' '}
        <Strong>Stop</Strong> prevents new runs; runs in progress finish unless you cancel them.
      </P>

      <H2 id="api">Manage automations with the API</H2>
      <P>
        <Code>POST /v1/automations</Code>, <Code>GET /v1/automations</Code>, <Code>GET</Code> /{' '}
        <Code>PATCH</Code> / <Code>DELETE /v1/automations/{'{id}'}</Code>, <Code>POST /v1/automations/{'{id}'}/stop</Code>,{' '}
        <Code>GET /v1/automations/{'{id}'}/runs</Code> and <Code>GET /v1/automations/{'{id}'}/runs/{'{run_id}'}</Code>.
        These need a full-access key that is not bound to a domain. <Code>steps</Code> and <Code>connections</Code> are sent together.
      </P>
      <Snippet code={CREATE} label="POST /v1/automations" />
      <Callout>
        An automation saves even with unfinished steps, but enabling it is refused until every step is complete - the
        response lists each issue by step key. Assistants connected over <DocLink to="mcp">MCP</DocLink> can build and
        run automations too.
      </Callout>
    </>
  )
}
