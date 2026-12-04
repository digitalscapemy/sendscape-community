<?php

namespace Tests\Feature;

use App\Mail\PlatformTemplateTest;
use App\Mail\QuotaAlert;
use App\Mail\SecurityAlert;
use App\Models\PlatformEmailTemplate;
use App\Models\User;
use App\Services\MailBranding;
use App\Services\PlatformMailer;
use App\Support\PlatformTemplateRenderer;
use App\Support\PlatformTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformEmailTemplateTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_default_renders_cleanly_with_the_logo(): void
    {
        $renderer = app(PlatformTemplateRenderer::class);

        foreach (array_keys(PlatformTemplates::all()) as $key) {
            $out = $renderer->render($key, PlatformTemplates::samples($key));

            $this->assertNotSame('', $out['subject'], $key);
            $this->assertStringNotContainsString('{{', $out['html'], $key);
            $this->assertDoesNotMatchRegularExpression('/\[\/?(button|callout|stats|row|code|eyebrow|muted)\b/', $out['body'], $key);
            $this->assertStringContainsString('email/sendscape-logo.png', $out['html'], $key);
            $this->assertSame([], $renderer->unknownTags($key, PlatformTemplates::defaultHtml($key)), $key);
            $this->assertSame([], $renderer->unknownTags($key, PlatformTemplates::get($key)['subject']), $key);
        }
    }

    public function test_every_mailable_resolves_a_registered_template(): void
    {
        foreach (glob(app_path('Mail/*.php')) as $file) {
            $class = 'App\\Mail\\'.basename($file, '.php');
            if (in_array(basename($file, '.php'), ['PlatformMail', 'PlatformTemplateTest'], true)) {
                continue;
            }
            $this->assertTrue(is_subclass_of($class, \App\Mail\PlatformMail::class), "$class must extend PlatformMail");
        }
    }

    public function test_values_are_escaped_and_cannot_inject_shortcodes(): void
    {
        $user = User::factory()->create(['name' => '<script>x</script> [button url="https://evil.test"]Click[/button]']);

        $html = (new QuotaAlert($user, 'warning', 800, 1000))->render();

        $this->assertStringNotContainsString('<script>x</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('href="https://evil.test"', $html);
    }

    public function test_an_override_replaces_subject_and_body_and_reset_restores_the_default(): void
    {
        $user = User::factory()->create(['name' => 'Ana']);
        PlatformEmailTemplate::create([
            'key' => 'quota.warning',
            'subject' => 'Heads up {{user_name}}',
            'html' => '<p>Custom for {{user_name}}: {{used}} of {{limit}}</p>',
        ]);

        $mail = new QuotaAlert($user, 'warning', 800, 1000);
        $this->assertSame('Heads up Ana', $mail->envelope()->subject);
        $this->assertStringContainsString('Custom for Ana: 800 of 1,000', $mail->render());

        PlatformEmailTemplate::where('key', 'quota.warning')->first()->delete();

        $mail = new QuotaAlert($user, 'warning', 800, 1000);
        $this->assertSame('You have used 80% of your monthly email limit', $mail->envelope()->subject);
        $this->assertStringNotContainsString('Custom for', $mail->render());
    }

    public function test_conditionals_pick_the_right_branch(): void
    {
        $r = app(PlatformTemplateRenderer::class);

        $this->assertSame('yes', $r->renderText('{{#if a}}yes{{else}}no{{/if}}', ['a' => '1']));
        $this->assertSame('no', $r->renderText('{{#if a}}yes{{else}}no{{/if}}', ['a' => '0']));
        $this->assertSame('in', $r->renderText('{{#if a}}{{#if b}}in{{/if}}{{/if}}', ['a' => '1', 'b' => 'x']));
    }

    public function test_a_disabled_template_is_not_sent_but_a_required_one_cannot_be_disabled(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        PlatformEmailTemplate::create(['key' => 'quota.warning', 'enabled' => false]);

        $this->assertFalse(app(PlatformMailer::class)->send($user, 'quota.month.warning', new QuotaAlert($user, 'warning', 800, 1000)));
        Mail::assertNothingQueued();

        // A row saying "off" on a required template is ignored.
        PlatformEmailTemplate::create(['key' => 'security.password_changed', 'enabled' => false]);
        $this->assertTrue(app(PlatformMailer::class)->send($user, 'security.password_changed', new SecurityAlert($user, 'security.password_changed')));
        Mail::assertQueued(SecurityAlert::class);
    }

    public function test_the_endpoints_are_operator_only(): void
    {
        $this->getJson('/api/superadmin/email-templates')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/superadmin/email-templates')->assertForbidden();
        $this->patchJson('/api/superadmin/email-templates/quota.warning', ['subject' => 'x'])->assertForbidden();
        $this->patchJson('/api/superadmin/email-branding', ['accent_color' => '#000000'])->assertForbidden();
    }

    public function test_an_operator_edits_previews_tests_and_resets_a_template(): void
    {
        Mail::fake();
        $operator = User::factory()->superadmin()->create();
        Sanctum::actingAs($operator);

        $list = $this->getJson('/api/superadmin/email-templates')->assertOk();
        $this->assertCount(count(PlatformTemplates::all()), $list->json('data'));

        $this->getJson('/api/superadmin/email-templates/nope')->assertNotFound();

        $this->patchJson('/api/superadmin/email-templates/quota.warning', [
            'subject' => 'Top up, {{user_name}}',
            'html' => '<p>Only {{used}} used</p>',
        ])->assertOk()
            ->assertJsonPath('data.subject', 'Top up, {{user_name}}')
            ->assertJsonPath('data.customized.html', true);

        $this->assertDatabaseHas('security_events', ['event' => 'admin.email_template_updated']);

        $preview = $this->postJson('/api/superadmin/email-templates/quota.warning/preview', [
            'subject' => 'Hi {{user_name}} {{nope}}',
            'html' => '<p>{{used}}</p>',
        ])->assertOk();
        $this->assertSame('Hi Alex Tan', $preview->json('data.subject'));
        $this->assertSame(['nope'], $preview->json('data.unknown_tags'));

        $this->postJson('/api/superadmin/email-templates/quota.warning/test', [])->assertOk()
            ->assertJsonPath('data.to', $operator->email);
        Mail::assertQueued(PlatformTemplateTest::class, fn ($m) => str_starts_with($m->envelope()->subject, '[TEST] Top up'));

        $this->deleteJson('/api/superadmin/email-templates/quota.warning')->assertOk()
            ->assertJsonPath('data.customized.html', false)
            ->assertJsonPath('data.subject', PlatformTemplates::get('quota.warning')['subject']);
        $this->assertDatabaseMissing('platform_email_templates', ['key' => 'quota.warning']);
    }

    public function test_a_required_template_cannot_be_switched_off_via_the_api(): void
    {
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->patchJson('/api/superadmin/email-templates/account.verify_email', ['enabled' => false])
            ->assertUnprocessable();

        $this->patchJson('/api/superadmin/email-templates/quota.warning', ['enabled' => false])
            ->assertOk()->assertJsonPath('data.enabled', false);
    }

    public function test_branding_changes_reach_the_rendered_mail(): void
    {
        Sanctum::actingAs(User::factory()->superadmin()->create());

        $this->patchJson('/api/superadmin/email-branding', ['accent_color' => 'red'])->assertUnprocessable();
        $this->patchJson('/api/superadmin/email-branding', [
            'accent_color' => '#0ea5e9',
            'logo_url' => 'https://cdn.example.com/logo.png',
            'footer_text' => 'Custom footer line',
        ])->assertOk()->assertJsonPath('data.values.accent_color', '#0ea5e9');

        $html = (new QuotaAlert(User::factory()->create(), 'warning', 800, 1000))->render();
        $this->assertStringContainsString('#0ea5e9', $html);
        $this->assertStringContainsString('https://cdn.example.com/logo.png', $html);
        $this->assertStringContainsString('Custom footer line', $html);

        $this->patchJson('/api/superadmin/email-branding', ['logo_url' => null])->assertOk();
        $this->assertStringContainsString(app(MailBranding::class)->defaultLogoUrl(), (new QuotaAlert(User::factory()->create(), 'warning', 800, 1000))->render());
    }
}
