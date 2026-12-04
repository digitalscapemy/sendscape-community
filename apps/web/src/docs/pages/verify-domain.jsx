import { Link } from 'react-router-dom'
import { FREE } from '../../lib/planCatalog'
import { Code, DocLink, H2, P, Strong, UL } from '../ui'
import { isCloud } from '../../edition'

export default function VerifyDomain() {
  return (
    <>
      <P>
        Add a domain under <Link to="/user/domains" className="text-accent hover:underline">Domains</Link> and
        Sendscape generates the DNS records for it. Create them at your DNS provider and the dashboard checks
        automatically every 15 seconds until they resolve. Verification usually completes within minutes, but DNS
        propagation can take up to 48 hours.
      </P>

      <H2 id="records">The records</H2>
      <UL>
        <li>
          <Strong>Domain verification</Strong> - three CNAME records that set up DKIM signing.
          These are what make the domain verified and able to send.
        </li>
        <li>
          <Strong>Sender branding</Strong> - an MX and an SPF TXT record on{' '}
          <Code>send.yourdomain.com</Code>, the custom MAIL FROM domain. Gmail then shows your own domain under
          &ldquo;mailed-by&rdquo;, and SPF aligns for DMARC. Sending works before these resolve.
        </li>
        <li>
          <Strong>DMARC (optional)</Strong> - a TXT record on <Code>_dmarc.yourdomain.com</Code>{' '}
          such as <Code>v=DMARC1; p=none;</Code>. Gmail and Yahoo expect one from bulk senders.
        </li>
      </UL>
      <P>
        For what each record proves and how they work together, read{' '}
        <Link to="/blog/spf-dkim-dmarc-explained" className="font-medium text-accent hover:underline">SPF vs DKIM vs DMARC, explained</Link>.
      </P>

      <H2 id="domain-connect">Add the records automatically</H2>
      <P>
        If your DNS is hosted by a provider that supports Domain Connect (Cloudflare, for example), the domain page
        shows an <em>Auto configure</em> button. One click and the provider adds the records for you, with your
        approval; the dashboard picks up the result straight away.
      </P>

      <H2 id="subdomains">Subdomains and limits</H2>
      <P>
        Once verified, you can send from any address at that domain - and at its subdomains. Verifying{' '}
        <Code>example.com</Code> also lets you send from <Code>news.example.com</Code> with no extra setup.
      </P>
      <P>
        To give a subdomain its own DKIM keys and reputation, add it as a domain of its own - but only after its root
        domain (such as <Code>example.com</Code> or <Code>example.com.my</Code>) is verified on your account. A
        subdomain added before its root is refused with <Code>subdomain_not_allowed</Code>, and a domain can be
        verified by only one account. Each subdomain counts as a sending domain
        {isCloud ? (
          <>
            : the Free plan includes {FREE.domains}; paid plans include more (see{' '}
            <DocLink to="quotas">Plans and quotas</DocLink>).
          </>
        ) : (
          <> against your account&apos;s domain limit (see <DocLink to="quotas">Sending limits</DocLink>).</>
        )}
      </P>
    </>
  )
}
