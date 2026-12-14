// send_logs.channel -> the label in the send log's Source column. API and
// MCP both go through the HTTP API; MCP = the hosted MCP server or the local
// `sendscape-mcp` package. Sandbox wins over the door it came through.
const LABELS = {
  api: 'API',
  mcp: 'MCP',
  smtp: 'SMTP',
  broadcast: 'Broadcast',
  automation: 'Automation',
  sandbox: 'Sandbox',
}

export function channelLabel(channel) {
  if (!channel) return '-'
  return LABELS[channel] || channel.charAt(0).toUpperCase() + channel.slice(1)
}
