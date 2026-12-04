# Connect n8n

Use Sendscape in an n8n workflow with built-in nodes - no custom node required. There are two options: the HTTP Request node with an API key, or the Send Email node with an SMTP credential.

Prefer the HTTP Request node. It surfaces Sendscape's JSON error codes directly in the workflow, which makes failures far easier to debug than an SMTP-level rejection.

{{snippets:n8n}}

## Notes

- In the HTTP Request node, use Generic Credential -> Header Auth rather than putting the key in a plain header field, so the key is not stored in the workflow JSON.
- The `from` address must be at a verified domain in both variants.
- A `429` from the HTTP Request node means the quota is exhausted; add a Wait node rather than retrying immediately.
