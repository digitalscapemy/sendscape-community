import { SITE_URL } from '../../lib/snippets'
import { P, Snippet } from '../ui'

const SKILL_INSTALL = [
  {
    label: 'Claude Code',
    code: `# Install the Sendscape skill into your project
mkdir -p .claude/skills
curl -L ${SITE_URL}/sendscape-skill.zip -o /tmp/sendscape-skill.zip
unzip -o /tmp/sendscape-skill.zip -d .claude/skills

# Or install it for every project on this machine:
#   unzip -o /tmp/sendscape-skill.zip -d ~/.claude/skills

# Then just ask, and it loads on its own:
#   "send a welcome email with Sendscape when a user signs up"`,
  },
  {
    label: 'Claude apps',
    code: `Download ${SITE_URL}/sendscape-skill.zip

Claude web / desktop
─────────────────────────────────
Settings -> Capabilities -> Skills -> Upload skill
Pick the downloaded sendscape-skill.zip.

The skill loads automatically whenever you mention
Sendscape, sending email, or one of its error codes.`,
  },
  {
    label: 'Other AI tools',
    code: `The bundle is plain markdown, so it works anywhere.
Browse or fetch the files directly:

  ${SITE_URL}/skills/sendscape/SKILL.md
  ${SITE_URL}/skills/sendscape/references/api.md
  ${SITE_URL}/skills/sendscape/references/smtp.md
  ${SITE_URL}/skills/sendscape/references/integrations.md

For Cursor, Windsurf or similar, paste SKILL.md into
your rules file and keep the references to hand.`,
  },
]

export default function AiAgents() {
  return (
    <>
      <P>
        If you build with Claude, Cursor or a similar assistant, install the Sendscape skill and it will write
        integration code against the real API instead of guessing. The bundle is generated from these docs, so the
        endpoint, request fields and error codes are always the ones documented here.
      </P>
      <P>
        {/* Relative so it resolves on dev and staging too; the snippets below
            need the absolute URL because they are copied into a shell. */}
        <a href="/sendscape-skill.zip" className="text-accent hover:underline" download>
          Download sendscape-skill.zip
        </a>
        {' '}- or point any assistant at <a href="/llms-full.txt" className="text-accent hover:underline">llms-full.txt</a>,
        the whole reference as one plain-text file.
      </P>
      <Snippet tabs={SKILL_INSTALL} />
    </>
  )
}
