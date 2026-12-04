import { Callout, Code, DocLink, DocTable, H2, P, Strong, UL } from '../ui'
import { SUPPORT_EMAIL } from '../../lib/snippets'

const NAME_EXAMPLES = {
  head: ['Dashboard shows', 'Enter at a provider that appends the domain', 'Result if you paste the full name'],
  rows: [
    ['abc123._domainkey.yourdomain.com', 'abc123._domainkey', 'abc123._domainkey.yourdomain.com.yourdomain.com'],
    ['send.yourdomain.com', 'send', 'send.yourdomain.com.yourdomain.com'],
  ],
}

export default function DomainNotVerifying() {
  return (
    <>
      <P>
        A domain has two parts on its page in the dashboard. <Strong>Domain verification</Strong> is three DKIM CNAME
        records - these alone decide whether you can send. <Strong>Sender branding</Strong> is an MX and an SPF TXT
        record on <Code>send.yourdomain.com</Code>, the custom MAIL FROM domain; sending works before they resolve.
        While anything is pending, the page checks again every 15 seconds on its own.
      </P>
      <P>If a section stays pending, go through these causes in order.</P>

      <H2 id="proxied-records">The CNAME records are proxied</H2>
      <P>
        On Cloudflare, DNS records can be proxied (an orange cloud). A proxied CNAME answers with Cloudflare&apos;s own
        addresses instead of the target, so the DKIM check never sees it. Edit each of the three CNAME records and set
        the proxy status to <Strong>DNS only</Strong> (grey cloud). Other providers with a proxy or &quot;CDN&quot;
        toggle need the same change.
      </P>

      <H2 id="doubled-name">The name is doubled</H2>
      <P>
        The dashboard shows each record&apos;s full name. Many DNS providers add your domain to whatever you type in the
        name field, so pasting the full name creates a record at the wrong place:
      </P>
      <DocTable head={NAME_EXAMPLES.head} rows={NAME_EXAMPLES.rows} />
      <P>
        If your provider shows the domain next to the name field, enter only the part before it. Check the saved
        record afterwards - its full name must match the dashboard exactly.
      </P>

      <H2 id="wrong-value">The value is wrong</H2>
      <UL>
        <li>Copy values with the copy button instead of retyping them; one wrong character breaks the record.</li>
        <li>Some providers add a trailing dot to CNAME and MX targets. That is fine - it means the same thing.</li>
        <li>Check you created the right record type: CNAME for the three DKIM records, MX and TXT for sender branding.</li>
      </UL>

      <H2 id="duplicate-records">Duplicate or old records</H2>
      <P>
        If you added the domain before, or tried another email provider, old records may still be there. A name can
        hold only one CNAME, so delete any earlier record with the same name before adding the new one. If you removed
        and re-added the domain in Sendscape, use the records the dashboard shows now.
      </P>

      <H2 id="mail-from-conflicts">MAIL FROM records conflict</H2>
      <P>
        Sender branding needs its own MX and TXT records on <Code>send.yourdomain.com</Code>. They fail when that name is
        already in use:
      </P>
      <UL>
        <li>
          A CNAME on <Code>send.yourdomain.com</Code> blocks every other record there. Remove it.
        </li>
        <li>
          Another MX record on the same name - from an earlier provider, for example - conflicts with ours. Keep only
          the MX record the dashboard shows.
        </li>
        <li>
          These records go on the <Code>send</Code> subdomain only. Do not change the MX or SPF records on your main
          domain - those handle your normal inbox.
        </li>
      </UL>
      <P>
        If sender branding shows as failed, fix the records and click <Strong>Check status</Strong> on the domain page
        to start the check again.
      </P>

      <H2 id="propagation">DNS has not propagated yet</H2>
      <P>
        Most providers publish changes within minutes, but it can take up to 48 hours, especially just after you change
        nameservers. Leave the domain page open or come back later and click <Strong>Check status</Strong>. You can look
        up what the world sees with a public DNS lookup tool or <Code>dig CNAME abc123._domainkey.yourdomain.com</Code>.
      </P>
      <Callout type="note">
        Make sure you edited DNS where your domain&apos;s nameservers actually point. If your domain was registered in
        one place but its DNS is hosted somewhere else, records added at the registrar have no effect.
      </Callout>

      <H2 id="domain-connect">Let Domain Connect add the records</H2>
      <P>
        If your DNS is hosted by a provider that supports Domain Connect, such as Cloudflare, the domain page shows an{' '}
        <Strong>Auto configure</Strong> button. Approve the change at your provider and the records are created with
        the right names and settings, which avoids every mistake above. If you cancel or decline at the provider, you
        can try again or add the records by hand.
      </P>

      <H2 id="already-verified-elsewhere">Verified by another account</H2>
      <P>
        A domain can be verified by only one Sendscape account. If another account already verified it, yours is
        refused with <Code>domain_claimed</Code>. Send from that account, ask its owner to add you as a{' '}
        <DocLink to="team">team member</DocLink>, or contact support if you own the domain and do not recognize the
        other account.
      </P>

      <P>
        Still stuck after 48 hours? Email <Code>{`${SUPPORT_EMAIL}`}</Code> with the domain name. The records themselves
        are explained in <DocLink to="verify-domain">Verify a domain</DocLink>.
      </P>
    </>
  )
}
