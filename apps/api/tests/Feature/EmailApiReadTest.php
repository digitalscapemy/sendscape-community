<?php

namespace Tests\Feature;

use App\Models\SendLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailApiReadTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected string $key;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();

        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
        $this->key = $this->postJson('/api/api-keys', ['name' => 'Test'])->assertCreated()->json('plaintext');
        $this->app['auth']->forgetGuards();
    }

    protected function fetch(string $uri)
    {
        return $this->withToken($this->key)->getJson($uri);
    }

    protected function log(User $user, array $attrs = [], ?int $daysAgo = null): SendLog
    {
        $log = SendLog::create(array_merge([
            'user_id' => $user->id,
            'ses_message_id' => 'ses-'.uniqid(),
            'from_address' => 'hi@example.com',
            'to_address' => 'a@dest.com',
            'subject' => 'Hi',
            'status' => 'accepted',
        ], $attrs));
        if ($daysAgo !== null) {
            $log->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
        }

        return $log;
    }

    public function test_show_returns_the_public_shape_and_404s_for_foreign_or_unknown_ids(): void
    {
        $mine = $this->log($this->user, ['recipients' => ['to' => ['a@dest.com'], 'cc' => ['c@dest.com'], 'bcc' => []], 'tags' => ['k' => 'v']]);
        $theirs = $this->log(User::factory()->create());

        $this->fetch("/v1/emails/{$mine->id}")
            ->assertOk()
            ->assertJsonPath('id', $mine->id)
            ->assertJsonPath('cc', ['c@dest.com'])
            ->assertJsonPath('tags.0.name', 'k')
            ->assertJsonMissingPath('user_id');

        $this->fetch("/v1/emails/{$theirs->id}")->assertStatus(404)->assertJsonPath('error', 'not_found');
        $this->fetch('/v1/emails/999999')->assertStatus(404)->assertJsonPath('error', 'not_found');
        $this->fetch('/v1/emails/abc')->assertStatus(404);
    }

    public function test_the_list_pages_newest_first_with_a_cursor(): void
    {
        $ids = [];
        for ($i = 0; $i < 25; $i++) {
            $ids[] = $this->log($this->user)->id;
        }
        $this->log(User::factory()->create()); // someone else's, never listed

        $page1 = $this->fetch('/v1/emails?limit=10')->assertOk()->json();
        $this->assertCount(10, $page1['data']);
        $this->assertTrue($page1['has_more']);
        $this->assertSame(array_reverse(array_slice($ids, 15, 10)), array_column($page1['data'], 'id'));

        $page2 = $this->fetch('/v1/emails?limit=10&cursor='.$page1['next_cursor'])->assertOk()->json();
        $this->assertSame(array_reverse(array_slice($ids, 5, 10)), array_column($page2['data'], 'id'));

        $page3 = $this->fetch('/v1/emails?limit=10&cursor='.$page2['next_cursor'])->assertOk()->json();
        $this->assertCount(5, $page3['data']);
        $this->assertFalse($page3['has_more']);
        $this->assertNull($page3['next_cursor']);

        $this->assertSame(20, count($this->fetch('/v1/emails')->json('data')));
    }

    public function test_a_bad_cursor_and_a_bad_limit_are_refused(): void
    {
        $this->fetch('/v1/emails?cursor=nonsense!')->assertStatus(422)->assertJsonPath('error', 'invalid_cursor');
        $this->fetch('/v1/emails?cursor='.base64_encode('abc'))->assertStatus(422)->assertJsonPath('error', 'invalid_cursor');
        $this->fetch('/v1/emails?limit=101')->assertStatus(422)->assertJsonValidationErrors(['limit']);
        $this->fetch('/v1/emails?tag=bad%20name')->assertStatus(422)->assertJsonValidationErrors(['tag']);
    }

    public function test_filters(): void
    {
        $this->log($this->user, ['status' => 'delivered', 'tags' => ['category' => 'welcome'], 'to_address' => 'Ali@Dest.com']);
        $this->log($this->user, ['status' => 'rejected', 'tags' => ['category' => 'receipt']]);
        $this->log($this->user, ['status' => 'failed', 'from_address' => 'other@example.com']);
        $this->log($this->user, ['status' => 'accepted'], daysAgo: 10);
        $this->log($this->user, ['status' => 'delayed']);

        $this->assertCount(1, $this->fetch('/v1/emails?status=delivered')->json('data'));
        $this->assertCount(2, $this->fetch('/v1/emails?status=failed')->json('data'), 'failed includes rejected');
        $this->assertCount(1, $this->fetch('/v1/emails?status=rejected')->json('data'));
        $this->assertCount(2, $this->fetch('/v1/emails?status=accepted')->json('data'), 'accepted includes delayed');
        $this->assertCount(1, $this->fetch('/v1/emails?status=delayed')->json('data'));
        $this->assertCount(2, $this->fetch('/v1/emails?tag=category')->json('data'));
        $this->assertCount(1, $this->fetch('/v1/emails?tag=category:welcome')->json('data'));
        $this->assertCount(0, $this->fetch('/v1/emails?tag=category:nope')->json('data'));
        $this->assertCount(1, $this->fetch('/v1/emails?to=ali%40dest.com')->json('data'));
        $this->assertCount(1, $this->fetch('/v1/emails?from=other%40example.com')->json('data'));
        $this->assertCount(4, $this->fetch('/v1/emails?since='.now()->subDay()->toDateString())->json('data'));
        $this->assertCount(1, $this->fetch('/v1/emails?until='.now()->subDays(5)->toDateString())->json('data'));
        $this->assertCount(1, $this->fetch('/v1/emails?since='.now()->subDays(11)->toDateString().'&until='.now()->subDays(9)->toDateString())->json('data'));
    }

    public function test_reads_have_their_own_rate_limit(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $this->fetch('/v1/emails?limit=1')->assertOk();
        }

        $this->fetch('/v1/emails?limit=1')->assertStatus(429)->assertJsonPath('error', 'rate_limited');
    }
}
