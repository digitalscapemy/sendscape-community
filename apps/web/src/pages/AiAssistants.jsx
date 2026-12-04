import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { Trash2 } from 'lucide-react'
import api from '../lib/api'
import { useAuth } from '../auth/AuthContext'
import { dashboardBase } from '../lib/paths'
import { Card, PageHeader } from '../components/ui'
import { formatDate, formatDateTimeShort } from '../lib/dates'
import SkeletonGroup, { SkeletonPageHeader, SkeletonTable } from '../components/Skeleton'
import useSkeletonGate from '../lib/useSkeletonGate'
import LoadError from '../components/LoadError'
import CopyableMono from '../components/CopyableMono'
import CodeBlock from '../components/CodeBlock'
import { LOCAL_MCP_PACKAGE, localMcpSnippets } from '../lib/snippets'

// Setup for each client. OAuth clients only need the URL - they discover the
// rest and send the person through sign-in + the consent screen. Config-file
// clients take an API key instead.
function setupTabs(endpoint) {
  return [
    {
      label: 'Claude',
      code: `1. Open claude.ai > Settings > Connectors > Add custom connector
2. Name: Sendscape
3. URL: ${endpoint}
4. Connect, sign in, pick the account and approve`,
    },
    {
      label: 'ChatGPT',
      code: `1. Open ChatGPT > Settings > Connectors (developer mode) > Create
2. URL: ${endpoint}
3. Authentication: OAuth
4. Connect, sign in, pick the account and approve`,
    },
    {
      label: 'Claude Code',
      code: `# OAuth (opens the browser to sign in):
claude mcp add --transport http sendscape ${endpoint}

# Or with an API key:
claude mcp add --transport http sendscape ${endpoint} \\
  --header "Authorization: Bearer YOUR_API_KEY"`,
    },
    {
      label: 'Cursor',
      code: `// ~/.cursor/mcp.json
{
  "mcpServers": {
    "sendscape": {
      "url": "${endpoint}"
    }
  }
}`,
    },
    {
      label: 'API key',
      code: `# Any MCP client that supports headers:
URL:    ${endpoint}
Header: Authorization: Bearer YOUR_API_KEY

# A full-access key can use every tool; a sending-only key
# can only send email.`,
    },
  ]
}

export default function AiAssistants() {
  const { account, user, can } = useAuth()
  const [data, setData] = useState(null)
  const [loadError, setLoadError] = useState(null)
  const [removing, setRemoving] = useState(null)
  const gate = useSkeletonGate(!!data)

  function load() {
    setLoadError(null)
    api
      .get('/mcp-connections')
      .then((r) => setData(r.data))
      .catch(setLoadError)
  }
  useEffect(load, [])

  async function disconnect(connection) {
    if (!confirm(`Disconnect ${connection.client_name}? It loses access immediately.`)) return
    setRemoving(connection.id)
    try {
      await api.delete(`/mcp-connections/${connection.id}`)
      load()
    } finally {
      setRemoving(null)
    }
  }

  if (loadError && !data) return <LoadError error={loadError} onRetry={load} />

  if (!gate.ready) {
    return !gate.showSkeleton ? null : (
      <SkeletonGroup>
        <SkeletonPageHeader />
        <SkeletonTable cols={4} rows={2} />
      </SkeletonGroup>
    )
  }

  const base = dashboardBase(account ?? user)

  return (
    <div>
      <PageHeader
        title="AI assistants"
        description="Let Claude, ChatGPT or Cursor send email and manage this account for you"
      />

      <Card className="p-5">
        <div className="text-xs font-medium text-muted">MCP server URL</div>
        <div className="mt-1.5">
          <CopyableMono value={data.endpoint} />
        </div>
        <p className="mt-3 text-sm text-muted">
          Add this URL to your assistant. It will ask you to sign in and pick which account it may use.
          It can only do what your role allows, and it always asks you to confirm before sending a
          broadcast or deleting anything.
        </p>
      </Card>

      <div className="mt-8">
        <h2 className="text-sm font-semibold text-text">Set up</h2>
        <p className="mb-3 mt-1 text-sm text-muted">
          Prefer a config file?{' '}
          {can('keys.read') ? (
            <Link to={`${base}/api-keys`} className="text-accent hover:underline">
              Create an API key
            </Link>
          ) : (
            'Ask an account admin for an API key'
          )}{' '}
          and send it as a Bearer token.
        </p>
        <CodeBlock tabs={setupTabs(data.endpoint)} />
      </div>

      <div className="mt-8">
        <h2 className="text-sm font-semibold text-text">Send files from your computer</h2>
        <p className="mb-3 mt-1 text-sm text-muted">
          The server above cannot read files on your computer. To attach local files or inline images, run the local
          server <code className="font-mono text-xs">{LOCAL_MCP_PACKAGE}</code> in Claude Code, Claude Desktop or
          Cursor with an API key.{' '}
          <Link to="/docs/mcp-local" className="text-accent hover:underline">
            How it works
          </Link>
        </p>
        <CodeBlock tabs={localMcpSnippets({ apiKey: 'YOUR_API_KEY' })} />
      </div>

      <div className="mt-8">
        <h2 className="mb-3 text-sm font-semibold text-text">Connected assistants</h2>
        {data.data.length === 0 ? (
          <Card className="p-5 text-sm text-muted">
            No assistant is connected over OAuth yet. Connections made with an API key are managed on the API
            Keys page.
          </Card>
        ) : (
          <Card className="overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b border-border text-left text-xs text-muted">
                    <th className="px-5 py-2.5 font-medium">Assistant</th>
                    <th className="hidden px-5 py-2.5 font-medium sm:table-cell">Connected by</th>
                    <th className="hidden px-5 py-2.5 font-medium md:table-cell">Last used</th>
                    <th className="hidden px-5 py-2.5 font-medium lg:table-cell">Connected</th>
                    <th className="w-12 px-5 py-2.5" />
                  </tr>
                </thead>
                <tbody className="divide-y divide-border">
                  {data.data.map((c) => (
                    <tr key={c.id}>
                      <td className="min-w-[9rem] px-5 py-3">
                        <div className="font-medium text-text">{c.client_name}</div>
                        <div className="mt-0.5 text-xs text-muted sm:hidden">
                          {c.mine ? 'You' : c.connected_by.name}
                        </div>
                      </td>
                      <td className="hidden whitespace-nowrap px-5 py-3 text-muted sm:table-cell">
                        {c.mine ? 'You' : c.connected_by.name}
                      </td>
                      <td className="hidden whitespace-nowrap px-5 py-3 text-xs text-muted md:table-cell">
                        {c.last_used_at ? formatDateTimeShort(c.last_used_at) : 'Never'}
                      </td>
                      <td className="hidden whitespace-nowrap px-5 py-3 text-xs text-muted lg:table-cell">
                        {formatDate(c.created_at)}
                      </td>
                      <td className="px-5 py-3 text-right">
                        <button
                          onClick={() => disconnect(c)}
                          disabled={removing === c.id}
                          title="Disconnect"
                          aria-label={`Disconnect ${c.client_name}`}
                          className="rounded-md p-1.5 text-muted hover:bg-danger-soft hover:text-danger disabled:opacity-50"
                        >
                          <Trash2 className="h-4 w-4" />
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </Card>
        )}
      </div>
    </div>
  )
}
