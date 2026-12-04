<?php

namespace App\Services;

use App\Models\Domain;

/**
 * Live DNS checks behind the "Sender logo (BIMI)" section of a domain. Read
 * only: nothing here is stored, and none of it gates sending or the domain's
 * Verified state. DMARC and BIMI records are the customer's to publish - we
 * never apply them (a DMARC write could clobber their policy).
 */
class BimiChecker
{
    public function __construct(protected DnsLookup $dns) {}

    /**
     * @return array{
     *     dmarc: array{record: ?string, host: ?string, policy: ?string, pct: int, enforced: bool},
     *     bimi_record: array{host: string, record: ?string, logo_url: ?string, vmc_url: ?string, matches: bool},
     *     suggested_record: ?array{name: string, type: string, value: string},
     *     logo_url: ?string, has_logo: bool, vmc_url: ?string, ready: bool
     * }
     */
    public function status(Domain $domain): array
    {
        $dmarc = $this->dmarc($domain->domain);
        $bimi = $this->bimi($domain->domain);
        $logoUrl = $domain->bimiLogoUrl();
        $bimi['matches'] = $logoUrl !== null && $bimi['logo_url'] === $logoUrl;

        return [
            'dmarc' => $dmarc,
            'bimi_record' => $bimi,
            'suggested_record' => $logoUrl ? [
                'name' => 'default._bimi.'.$domain->domain,
                'type' => 'TXT',
                'value' => 'v=BIMI1; l='.$logoUrl.'; a='.($domain->bimi_vmc_url ?? ''),
            ] : null,
            'logo_url' => $logoUrl,
            'has_logo' => $logoUrl !== null,
            'vmc_url' => $domain->bimi_vmc_url,
            'ready' => $dmarc['enforced'] && $bimi['matches'],
        ];
    }

    /**
     * The DMARC policy that applies to $domain: its own _dmarc record, or the
     * nearest parent's (organizational-domain fallback, approximated by
     * walking up the labels rather than consulting the public suffix list).
     *
     * @return array{record: ?string, host: ?string, policy: ?string, pct: int, enforced: bool}
     */
    public function dmarc(string $domain): array
    {
        $labels = explode('.', strtolower($domain));
        $isSubdomain = false;

        while (count($labels) >= 2) {
            $host = '_dmarc.'.implode('.', $labels);
            $record = $this->firstRecord($this->dns->txt($host), 'v=DMARC1');

            if ($record !== null) {
                $tags = $this->tags($record);
                // A parent record's sp= governs its subdomains when present.
                $policy = strtolower(($isSubdomain ? ($tags['sp'] ?? null) : null) ?? $tags['p'] ?? '') ?: null;
                $pct = isset($tags['pct']) && is_numeric($tags['pct']) ? (int) $tags['pct'] : 100;

                return [
                    'record' => $record,
                    'host' => $host,
                    'policy' => $policy,
                    'pct' => $pct,
                    'enforced' => in_array($policy, ['quarantine', 'reject'], true) && $pct === 100,
                ];
            }

            array_shift($labels);
            $isSubdomain = true;
        }

        return ['record' => null, 'host' => null, 'policy' => null, 'pct' => 100, 'enforced' => false];
    }

    /**
     * @return array{host: string, record: ?string, logo_url: ?string, vmc_url: ?string}
     */
    public function bimi(string $domain): array
    {
        $host = 'default._bimi.'.strtolower($domain);
        $record = $this->firstRecord($this->dns->txt($host), 'v=BIMI1');
        $tags = $record ? $this->tags($record) : [];

        return [
            'host' => $host,
            'record' => $record,
            'logo_url' => ($tags['l'] ?? '') ?: null,
            'vmc_url' => ($tags['a'] ?? '') ?: null,
        ];
    }

    /**
     * @param  array<int, string>  $records
     */
    protected function firstRecord(array $records, string $version): ?string
    {
        foreach ($records as $record) {
            if (stripos(ltrim($record), $version) === 0) {
                return trim($record);
            }
        }

        return null;
    }

    /**
     * "v=DMARC1; p=reject; pct=100" -> ['v' => 'DMARC1', 'p' => 'reject', 'pct' => '100']
     *
     * @return array<string, string>
     */
    protected function tags(string $record): array
    {
        $tags = [];
        foreach (explode(';', $record) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $key = strtolower(trim($key));
            if ($key !== '') {
                $tags[$key] = trim($value);
            }
        }

        return $tags;
    }
}
