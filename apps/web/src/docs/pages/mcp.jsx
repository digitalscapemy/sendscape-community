import { MCP_URL, SANDBOX_DOMAIN, mcpSnippets } from '../../lib/snippets'
import { Code, DocLink, DocTable, H2, P, Snippet, UL } from '../ui'

const MCP_SETUP = mcpSnippets()

const MCP_TOOLS = {
  head: ['Area', 'Tools'],
  rows: [
    ['Email', 'send_email, send_batch_emails, list_emails, get_email'],
    ['Files', 'create_upload, get_upload, upload_from_url'],
    ['Account', 'get_account_overview, get_send_stats'],
    ['Domains', 'list_domains, get_domain, add_domain, verify_domain'],
    ['Contacts', 'list_contacts, add_contacts, update_contact, delete_contact, list_contact_groups, create_contact_group, list_segments'],
    ['Broadcasts', 'list_broadcasts, get_broadcast, create_broadcast, update_broadcast, count_broadcast_audience, send_test_broadcast, send_broadcast, cancel_broadcast'],
    ['Suppressions', 'list_suppressions, add_suppression, remove_suppression'],
    ['Webhooks', 'list_webhooks, create_webhook, delete_webhook, list_webhook_deliveries'],
  ],
}

export default function Mcp() {
  return (
    <>
      <P>
        Sendscape runs a remote MCP server, so an AI assistant can work in your account for you: send an email, check
        whether it was delivered, add and verify a domain, import contacts, draft and schedule a broadcast. The server
        URL is <Code>{MCP_URL}</Code>.
      </P>

      <H2 id="connect">Connect</H2>
      <P>
        Add the URL to your assistant. It opens Sendscape to sign in, then asks which account it may use and for your
        approval. Connections are listed, and can be disconnected, under AI Assistants in the dashboard.
      </P>
      <Snippet tabs={MCP_SETUP} />

      <H2 id="api-key">With an API key</H2>
      <P>
        Clients that take a config file can skip signing in and send an API key instead:{' '}
        <Code>Authorization: Bearer YOUR_API_KEY</Code>. A full-access key can use every tool on its own account. A
        sending-only key can only send email, and a key bound to one domain can only send from that domain - the same
        rules as the <DocLink to="http-api">HTTP API</DocLink>.
      </P>

      <H2 id="tools">Tools</H2>
      <DocTable {...MCP_TOOLS} />

      <H2 id="safety">What it can and cannot do</H2>
      <UL>
        <li>
          It acts on one account, with your role on it. A viewer&apos;s assistant can read logs and stats but not send
          or change anything. Removing someone from the team cuts their assistant off immediately.
        </li>
        <li>
          Sending a broadcast, deleting a contact or webhook, and removing a suppression take two steps: the assistant
          first gets a summary (for a broadcast: subject, sender and recipient count) and must show it to you before it
          can confirm.
        </li>
        <li>
          Every send goes through the same rules as the API: verified domains only, suppressed recipients refused,
          quotas and the reputation thresholds apply.
        </li>
        <li>It cannot delete a domain, create API keys, invite teammates or touch billing.</li>
      </UL>
      <P>
        To try it without emailing anyone, ask it to send to <Code>{`delivered@${SANDBOX_DOMAIN}`}</Code>.
      </P>
      <P>
        Files you attach in the chat can be sent too: in ChatGPT the assistant passes them straight through; in Claude
        it gives you a one-time upload link. Uploads are email attachments only, kept 7 days (100 MB of live uploads per account). Images in a body go in as inline cid: attachments or a URL you host. See{' '}
        <DocLink to="attachments">Attachments</DocLink>. For files on your own computer, the{' '}
        <DocLink to="mcp-local">local MCP server</DocLink> (<Code>npx sendscape-mcp</Code>) reads them directly.
      </P>
    </>
  )
}
