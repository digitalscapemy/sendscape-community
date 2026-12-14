<?php

namespace Tests\Feature;

use App\Services\MailBranding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MailPersonaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.name' => 'Sendscape', 'app.frontend_url' => 'https://sendscape.ai', 'mail.sales_inbox' => 'support@sendscape.ai']);
    }

    public function test_welcome_comes_from_the_founder_and_replies_go_to_support(): void
    {
        $p = app(MailBranding::class)->persona('account.welcome');

        $this->assertSame('Mikhail from Sendscape', $p['name']);
        $this->assertSame('mikhail@sendscape.ai', $p['email']);
        $this->assertSame('support@sendscape.ai', $p['reply_to']);
    }

    public function test_account_mail_comes_from_support(): void
    {
        $p = app(MailBranding::class)->persona('account.paused');

        $this->assertSame('Wan from Sendscape', $p['name']);
        $this->assertSame('support@sendscape.ai', $p['email']);
    }

    public function test_security_and_billing_stay_from_the_brand(): void
    {
        $this->assertNull(app(MailBranding::class)->persona('security.password_reset'));
        $this->assertNull(app(MailBranding::class)->persona('billing.receipt'));
    }

    public function test_the_operator_can_rename_a_persona(): void
    {
        app(MailBranding::class)->set('support_name', 'Aisyah');

        $this->assertSame('Aisyah from Sendscape', app(MailBranding::class)->persona('appeal.decided')['name']);
    }

    public function test_the_envelope_carries_the_persona(): void
    {
        $user = \App\Models\User::factory()->create();
        $mail = new \App\Mail\WelcomeEmail($user);

        $env = $mail->envelope();
        $this->assertSame('mikhail@sendscape.ai', $env->from->address);
        $this->assertSame('Mikhail from Sendscape', $env->from->name);
        $this->assertSame('support@sendscape.ai', $env->replyTo[0]->address);
    }
}
