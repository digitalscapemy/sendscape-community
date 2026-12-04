import { PLAN_BASES, num } from '../../lib/planCatalog'
import { Callout, Code, DocLink, DocTable, H2, H3, P, Snippet, Strong, UL } from '../ui'

const CONTACT_LIMITS = {
  head: ['Marketing plan', 'Contacts'],
  rows: PLAN_BASES.marketing.map((p) => [p.label.replace('Marketing ', ''), num(p.contact_limit)]),
}

const CSV_EXAMPLE = `email,first_name,last_name,city,plan
ada@example.com,Ada,Lovelace,London,pro
grace@example.com,Grace,Hopper,New York,free`

const SEGMENT_FIELDS = {
  head: ['Field', 'Operators'],
  rows: [
    ['Email, First name, Last name', 'is, is not, contains, starts with, ends with, is set, is empty'],
    ['Any custom property', 'is, is not, contains, starts with, ends with, is set, is empty'],
    ['Group', 'is in, is not in'],
    ['Subscription', 'is subscribed, is unsubscribed'],
  ],
}

export default function Contacts() {
  return (
    <>
      <P>
        Contacts are the people you send <DocLink to="broadcasts">broadcasts</DocLink> to. Each has an email address,
        an optional first and last name, custom properties, and any number of groups. Manage them under{' '}
        <Strong>Audience</Strong> in the sidebar, then <Strong>Contacts</Strong>.
      </P>
      <P>
        Contacts are for marketing email only. Transactional sends through the API or SMTP never need a contact.
      </P>

      <H2 id="add-contacts">Add contacts</H2>
      <P>
        Add one at a time with <Strong>Add contact</Strong>, or bring a list in with <Strong>Import CSV</Strong>. An
        address can only exist once per account; adding it again is refused as a duplicate.
      </P>

      <H2 id="csv-import">Import a CSV</H2>
      <P>The file needs a header row. Columns are matched by their header name:</P>
      <UL>
        <li>
          <Strong>Email</Strong> - the first column whose header contains &quot;email&quot;. Required; a file without
          one is refused.
        </li>
        <li>
          <Strong>First name</Strong> - a header containing &quot;first&quot;, or exactly &quot;name&quot;.
        </li>
        <li>
          <Strong>Last name</Strong> - a header containing &quot;last&quot;.
        </li>
        <li>
          <Strong>Every other column</Strong> becomes a custom property, keyed by its header: lowercased, spaces and
          hyphens turned into underscores, other characters dropped. <Code>Company Size</Code> becomes{' '}
          <Code>company_size</Code>. Up to 20 extra columns are kept; blank cells are skipped.
        </li>
      </UL>
      <Snippet code={CSV_EXAMPLE} label="contacts.csv" />
      <P>
        You can add every imported contact to one or more groups as part of the import. When it finishes you see how
        many rows were imported and how many were skipped:
      </P>
      <UL>
        <li>
          <Strong>Duplicates</Strong> - the address is already a contact. It is left unchanged, but it is still added
          to the groups you picked.
        </li>
        <li>
          <Strong>Invalid</Strong> - the email address is not valid.
        </li>
        <li>
          <Strong>Contact limit reached</Strong> - the row would take you past your plan&apos;s contact limit.
        </li>
      </UL>

      <H2 id="properties">Custom properties</H2>
      <P>
        Properties store anything else you know about a contact - a city, a plan, a signup source - and render in a
        broadcast as a merge tag such as <Code>{'{{city}}'}</Code>. Set them on import or from the contact&apos;s
        details.
      </P>
      <UL>
        <li>Up to 20 properties per contact.</li>
        <li>
          Names are 1-40 characters of lowercase letters, digits and underscores, such as <Code>signup_source</Code>.
        </li>
        <li>Values are text, up to 255 characters.</li>
        <li>
          <Code>email</Code>, <Code>first_name</Code>, <Code>last_name</Code> and <Code>unsubscribe_url</Code> are
          built-in fields and cannot be used as property names.
        </li>
      </UL>

      <H2 id="groups">Groups</H2>
      <P>
        Groups are fixed lists you manage yourself, such as &quot;Customers&quot; or &quot;Beta testers&quot;. A
        contact can be in any number of groups. Create them from <Strong>Manage groups</Strong> on the Contacts page, then
        assign contacts from their details or during an import. Deleting a group never deletes its contacts.
      </P>

      <H2 id="segments">Segments</H2>
      <P>
        A segment is a saved set of rules instead of a fixed list - for example &quot;city is London and is in group
        Customers&quot;. It is evaluated when you use it, so contacts who start or stop matching are picked up
        automatically. Build them from <Strong>Segments</Strong> on the Contacts page.
      </P>
      <P>
        A segment has 1 to 10 conditions, and matches contacts that meet <Strong>all</Strong> of them or{' '}
        <Strong>any</Strong> of them. Text comparisons ignore case.
      </P>
      <DocTable head={SEGMENT_FIELDS.head} rows={SEGMENT_FIELDS.rows} />
      <P>
        A blank or missing value counts as &quot;is empty&quot; and as not equal for &quot;is not&quot;. If a segment
        refers to a group that was later deleted, &quot;is in&quot; matches no one and &quot;is not in&quot; matches
        everyone.
      </P>

      <H2 id="unsubscribes">Unsubscribes</H2>
      <P>
        Every broadcast carries a one-click unsubscribe link. A contact who uses it is marked unsubscribed and is left
        out of every future broadcast, whatever group or segment you send to.
      </P>
      <H3 id="unsubscribes-are-remembered">Unsubscribes are remembered</H3>
      <P>
        Deleting an unsubscribed contact does not forget the opt-out. If the same address is added again - by hand or
        in a later CSV import - it comes back unsubscribed. Only resubscribing the contact from its details in the
        dashboard lifts it, and that is recorded in your account activity.
      </P>
      <Callout type="warning">
        Only resubscribe someone who has asked to hear from you again. Mailing people who opted out leads to spam
        complaints - see <DocLink to="deliverability">Deliverability</DocLink>.
      </Callout>

      <H2 id="contact-limits">Contact limits</H2>
      <P>
        Marketing plans are priced by the number of contacts you store, subscribed or not. Broadcast sends do not use
        your transactional email quota.
      </P>
      <DocTable head={CONTACT_LIMITS.head} rows={CONTACT_LIMITS.rows} />
      <P>
        At the limit, new contacts are refused until you delete some or upgrade your marketing plan. See{' '}
        <DocLink to="quotas">Limits and plans</DocLink>.
      </P>
    </>
  )
}
