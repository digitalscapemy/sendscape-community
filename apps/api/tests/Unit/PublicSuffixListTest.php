<?php

namespace Tests\Unit;

use App\Support\PublicSuffixList;
use Tests\TestCase;

class PublicSuffixListTest extends TestCase
{
    protected function list(): PublicSuffixList
    {
        return PublicSuffixList::fromString(file_get_contents(resource_path(PublicSuffixList::BUNDLED_PATH)));
    }

    /**
     * The official vectors from github.com/publicsuffix/list (tests/test_psl.txt):
     * wildcards (*.ck, *.mm), exceptions (!www.ck, !city.kobe.jp), deep
     * Japanese and US K12 suffixes, unlisted TLDs, IDN in both forms.
     */
    public function test_official_public_suffix_test_vectors(): void
    {
        $list = $this->list();
        $lines = file(base_path('tests/Fixtures/psl_test_vectors.txt'));
        $ran = 0;

        foreach ($lines as $line) {
            if (! preg_match("/^checkPublicSuffix\\((null|'([^']*)'), (null|'([^']*)')\\);/u", trim($line), $m)) {
                continue;
            }

            if ($m[1] === 'null') {
                continue;
            }

            $expected = ($m[3] ?? 'null') === 'null' ? null : idn_to_ascii($m[4], IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

            // The vectors assume the full list (uk.com is a PRIVATE-section rule).
            $this->assertSame($expected, $list->registrableDomain($m[2], icannOnly: false), "registrableDomain('{$m[2]}')");
            $ran++;
        }

        $this->assertGreaterThan(70, $ran);
    }

    public function test_roots_versus_subdomains_we_care_about(): void
    {
        $list = $this->list();

        foreach (['syarikat.com.my', 'sekolah.edu.my', 'agensi.gov.my', 'kedai.my', 'example.co.uk',
            'lovie.me', 'shop.com.au', 'firma.com.br', 'example.co.jp', 'city.kawasaki.jp',
            'brand.co.id', 'site.org.sg'] as $root) {
            $this->assertTrue($list->isRegistrableDomain($root), "{$root} is a domain");
        }

        foreach (['x.lovie.me' => 'lovie.me', 'mail.syarikat.com.my' => 'syarikat.com.my',
            'a.b.example.co.uk' => 'example.co.uk', 'news.KEDAI.my' => 'kedai.my'] as $sub => $root) {
            $this->assertFalse($list->isRegistrableDomain($sub), "{$sub} is a subdomain");
            $this->assertSame($root, $list->registrableDomain($sub));
        }

        // A suffix on its own is nobody's domain.
        foreach (['com.my', 'my', 'co.uk', 'ac.jp', 'x.kawasaki.jp'] as $suffix) {
            $this->assertNull($list->registrableDomain($suffix), $suffix);
        }
    }

    public function test_private_section_providers_are_not_roots_by_default(): void
    {
        $list = $this->list();

        // duckdns.org hands out free subdomains: not a domain of its own here.
        $this->assertSame('duckdns.org', $list->registrableDomain('spam.duckdns.org'));
        $this->assertFalse($list->isRegistrableDomain('spam.duckdns.org'));

        // ...although the full list (browsers' view) does treat it as one.
        $this->assertSame('spam.duckdns.org', $list->registrableDomain('spam.duckdns.org', icannOnly: false));
    }

    public function test_sanity_check_rejects_garbage(): void
    {
        $this->assertTrue(PublicSuffixList::looksValid(file_get_contents(resource_path(PublicSuffixList::BUNDLED_PATH))));
        $this->assertFalse(PublicSuffixList::looksValid('<html>Service Unavailable</html>'));
        $this->assertFalse(PublicSuffixList::looksValid("// ===BEGIN ICANN DOMAINS===\ncom\n// ===BEGIN PRIVATE DOMAINS===\n"));
    }
}
