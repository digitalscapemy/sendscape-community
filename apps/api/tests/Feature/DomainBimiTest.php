<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\User;
use App\Services\DnsLookup;
use App\Support\BimiSvg;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Sender logo (BIMI): live DMARC/BIMI checks, the SVG Tiny PS validator that
 * also guards the public logo route, and account scoping.
 */
class DomainBimiTest extends TestCase
{
    use RefreshDatabase;

    /** Fake DNS answers, host => TXT values. */
    public array $txt = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->txt = [];
        $test = $this;
        $this->app->instance(DnsLookup::class, new class($test) extends DnsLookup
        {
            public function __construct(protected $test) {}

            public function txt(string $host): array
            {
                return $this->test->txt[$host] ?? [];
            }
        });

        config(['app.url' => 'https://api.sendscape.test']);
    }

    protected function makeDomain(?User $user = null, string $name = 'kites.my'): Domain
    {
        return Domain::create([
            'user_id' => ($user ?? User::factory()->create())->id,
            'domain' => $name,
            'dkim_tokens' => ['t1'],
            'verification_status' => 'verified',
        ]);
    }

    protected function validSvg(string $extra = '', string $viewBox = '0 0 512 512', bool $title = true): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<svg xmlns="http://www.w3.org/2000/svg" version="1.2" baseProfile="tiny-ps" viewBox="'.$viewBox.'">'
            .($title ? '<title>Kites</title>' : '')
            .'<rect width="512" height="512" fill="#6d28d9"/>'.$extra.'</svg>';
    }

    protected function bimiStatus(Domain $domain): array
    {
        Sanctum::actingAs($domain->user);

        return $this->getJson("/api/domains/{$domain->id}/bimi")->assertOk()->json('data');
    }

    public function test_dmarc_p_none_is_not_enforced(): void
    {
        $domain = $this->makeDomain();
        $this->txt['_dmarc.kites.my'] = ['v=DMARC1; p=none; rua=mailto:a@kites.my'];

        $data = $this->bimiStatus($domain);

        $this->assertSame('none', $data['dmarc']['policy']);
        $this->assertFalse($data['dmarc']['enforced']);
        $this->assertFalse($data['ready']);
    }

    public function test_dmarc_partial_pct_is_not_enforced(): void
    {
        $domain = $this->makeDomain();
        $this->txt['_dmarc.kites.my'] = ['v=DMARC1; p=reject; pct=50'];

        $data = $this->bimiStatus($domain);

        $this->assertSame(50, $data['dmarc']['pct']);
        $this->assertFalse($data['dmarc']['enforced']);
    }

    public function test_dmarc_quarantine_is_enforced(): void
    {
        $domain = $this->makeDomain();
        $this->txt['_dmarc.kites.my'] = ['v=DMARC1; p=quarantine'];

        $this->assertTrue($this->bimiStatus($domain)['dmarc']['enforced']);
    }

    public function test_subdomain_falls_back_to_parent_dmarc_and_uses_sp(): void
    {
        $domain = $this->makeDomain(name: 'mail.kites.my');
        $this->txt['_dmarc.kites.my'] = ['v=DMARC1; p=reject; sp=none'];

        $dmarc = $this->bimiStatus($domain)['dmarc'];

        $this->assertSame('_dmarc.kites.my', $dmarc['host']);
        $this->assertSame('none', $dmarc['policy']);
        $this->assertFalse($dmarc['enforced']);
    }

    public function test_missing_dmarc_reports_nothing(): void
    {
        $dmarc = $this->bimiStatus($this->makeDomain())['dmarc'];

        $this->assertNull($dmarc['record']);
        $this->assertFalse($dmarc['enforced']);
    }

    public function test_upload_logo_and_ready_when_record_matches(): void
    {
        $domain = $this->makeDomain();
        Sanctum::actingAs($domain->user);
        $this->txt['_dmarc.kites.my'] = ['v=DMARC1; p=reject'];

        $data = $this->putJson("/api/domains/{$domain->id}/bimi/logo", ['svg' => $this->validSvg()])
            ->assertOk()->json('data');

        $this->assertTrue($data['has_logo']);
        $this->assertStringStartsWith('https://api.sendscape.test/api/bimi/', $data['logo_url']);
        $this->assertSame('default._bimi.kites.my', $data['suggested_record']['name']);
        $this->assertFalse($data['ready']);

        $this->txt['default._bimi.kites.my'] = ['v=BIMI1; l='.$data['logo_url'].'; a='];
        $data = $this->bimiStatus($domain->fresh());

        $this->assertTrue($data['bimi_record']['matches']);
        $this->assertTrue($data['ready']);
    }

    public function test_published_record_pointing_elsewhere_does_not_match(): void
    {
        $domain = $this->makeDomain();
        $domain->update(['bimi_logo_svg' => $this->validSvg(), 'bimi_logo_token' => str_repeat('a', 40)]);
        $this->txt['_dmarc.kites.my'] = ['v=DMARC1; p=reject'];
        $this->txt['default._bimi.kites.my'] = ['v=BIMI1; l=https://cdn.example.com/logo.svg'];

        $data = $this->bimiStatus($domain);

        $this->assertSame('https://cdn.example.com/logo.svg', $data['bimi_record']['logo_url']);
        $this->assertFalse($data['bimi_record']['matches']);
        $this->assertFalse($data['ready']);
    }

    public function test_reupload_keeps_the_token(): void
    {
        $domain = $this->makeDomain();
        Sanctum::actingAs($domain->user);

        $first = $this->putJson("/api/domains/{$domain->id}/bimi/logo", ['svg' => $this->validSvg()])->json('data.logo_url');
        $second = $this->putJson("/api/domains/{$domain->id}/bimi/logo", ['svg' => $this->validSvg('<circle r="5"/>')])->json('data.logo_url');

        $this->assertSame($first, $second);
    }

    public function test_validator_accepts_a_tiny_ps_logo(): void
    {
        $this->assertSame([], BimiSvg::errors($this->validSvg()));
    }

    public function test_validator_rejects_bad_files(): void
    {
        $this->assertNotEmpty(BimiSvg::errors($this->validSvg('<script>alert(1)</script>')));
        $this->assertNotEmpty(BimiSvg::errors($this->validSvg('<rect onload="x()"/>')));
        $this->assertNotEmpty(BimiSvg::errors($this->validSvg('<use href="https://evil.test/x.svg#a"/>')));
        $this->assertNotEmpty(BimiSvg::errors($this->validSvg(viewBox: '0 0 512 256')));
        $this->assertNotEmpty(BimiSvg::errors($this->validSvg(title: false)));
        $this->assertNotEmpty(BimiSvg::errors('<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]>'.$this->validSvg()));
        $this->assertNotEmpty(BimiSvg::errors(str_replace('tiny-ps', 'full', $this->validSvg())));
        $this->assertNotEmpty(BimiSvg::errors($this->validSvg('<!-- '.str_repeat('x', 33 * 1024).' -->')));
        $this->assertNotEmpty(BimiSvg::errors('not svg'));
    }

    public function test_invalid_upload_returns_reasons(): void
    {
        $domain = $this->makeDomain();
        Sanctum::actingAs($domain->user);

        $this->putJson("/api/domains/{$domain->id}/bimi/logo", ['svg' => $this->validSvg(title: false)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('svg');

        $this->assertNull($domain->fresh()->bimi_logo_token);
    }

    public function test_public_route_serves_logo_with_safe_headers(): void
    {
        $domain = $this->makeDomain();
        $token = str_repeat('b', 40);
        $domain->update(['bimi_logo_svg' => $this->validSvg(), 'bimi_logo_token' => $token]);

        $response = $this->get("/api/bimi/{$token}.svg")->assertOk();

        $this->assertStringStartsWith('image/svg+xml', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString("default-src 'none'", $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('tiny-ps', $response->getContent());
    }

    public function test_public_route_404s_for_unknown_or_deleted(): void
    {
        $this->get('/api/bimi/'.str_repeat('c', 40).'.svg')->assertNotFound();

        $domain = $this->makeDomain();
        $token = str_repeat('d', 40);
        $domain->update(['bimi_logo_svg' => $this->validSvg(), 'bimi_logo_token' => $token]);
        $domain->delete();

        $this->get("/api/bimi/{$token}.svg")->assertNotFound();
    }

    public function test_remove_logo(): void
    {
        $domain = $this->makeDomain();
        $domain->update(['bimi_logo_svg' => $this->validSvg(), 'bimi_logo_token' => str_repeat('e', 40)]);
        Sanctum::actingAs($domain->user);

        $this->deleteJson("/api/domains/{$domain->id}/bimi/logo")->assertOk()->assertJsonPath('data.has_logo', false);
        $this->assertNull($domain->fresh()->bimi_logo_svg);
    }

    public function test_vmc_url_must_be_https(): void
    {
        $domain = $this->makeDomain();
        $domain->update(['bimi_logo_svg' => $this->validSvg(), 'bimi_logo_token' => str_repeat('f', 40)]);
        Sanctum::actingAs($domain->user);

        $this->patchJson("/api/domains/{$domain->id}/bimi", ['vmc_url' => 'http://kites.my/vmc.pem'])->assertStatus(422);

        $data = $this->patchJson("/api/domains/{$domain->id}/bimi", ['vmc_url' => 'https://kites.my/vmc.pem'])
            ->assertOk()->json('data');
        $this->assertStringEndsWith('a=https://kites.my/vmc.pem', $data['suggested_record']['value']);

        $this->patchJson("/api/domains/{$domain->id}/bimi", ['vmc_url' => null])->assertOk()->assertJsonPath('data.vmc_url', null);
    }

    public function test_other_accounts_are_forbidden(): void
    {
        $domain = $this->makeDomain();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/domains/{$domain->id}/bimi")->assertNotFound();
        $this->putJson("/api/domains/{$domain->id}/bimi/logo", ['svg' => $this->validSvg()])->assertNotFound();
        $this->deleteJson("/api/domains/{$domain->id}/bimi/logo")->assertNotFound();
        $this->patchJson("/api/domains/{$domain->id}/bimi", ['vmc_url' => null])->assertNotFound();
    }
}
