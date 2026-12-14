<?php

namespace Tests\Feature\Mcp;

use App\Models\ApiKey;
use App\Models\Upload;
use App\Models\User;
use App\Services\DnsLookup;
use App\Services\UploadStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Files from an AI chat: create_upload -> (browser page | PUT) -> get_upload
 * -> send_email attachments[].upload_id, hosted images at /i/, ChatGPT's
 * file params, and the account boundary around all of it.
 */
class McpUploadToolsTest extends McpTestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private User $user;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('uploads.disk', Storage::fake('uploads'));
        $this->user = User::factory()->create();
        [, $this->key] = ApiKey::mint($this->user, 'agent');
    }

    private function use(string $tool, array $args = [], ?string $key = null)
    {
        return $this->callTool($key ?? $this->key, $tool, $args)->assertOk();
    }

    private function createUpload(string $filename): Upload
    {
        $id = $this->use('create_upload', ['filename' => $filename])
            ->assertJsonPath('result.isError', false)
            ->json('result.structuredContent.upload_id');

        return Upload::findOrFail($id);
    }

    public function test_tools_are_listed_and_upload_from_url_carries_chatgpt_file_params(): void
    {
        $tools = collect($this->mcp($this->key, 'tools/list')->assertOk()->json('result.tools'))->keyBy('name');

        $this->assertTrue($tools->has('create_upload'));
        $this->assertTrue($tools->has('get_upload'));
        $this->assertSame(['file'], $tools['upload_from_url']['_meta']['openai/fileParams']);
        $this->assertSame(['files'], $tools['send_email']['_meta']['openai/fileParams']);
    }

    public function test_browser_upload_then_send_by_upload_id(): void
    {
        $this->verifiedDomain($this->user);
        $upload = $this->createUpload('guess.pdf');

        $this->use('get_upload', ['upload_id' => $upload->id])->assertJsonPath('result.structuredContent.status', 'pending');

        $this->get('/upload/'.$upload->token)->assertOk()->assertSee('guess.pdf');
        $this->post('/upload/'.$upload->token, [
            'file' => UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\n%test\n"),
        ])->assertOk()->assertSee('Uploaded');

        // Single use.
        $this->get('/upload/'.$upload->token)->assertNotFound();

        $this->use('get_upload', ['upload_id' => $upload->id])
            ->assertJsonPath('result.structuredContent.status', 'ready')
            ->assertJsonPath('result.structuredContent.filename', 'invoice.pdf');

        $this->use('send_email', [
            'from' => 'a@example.com', 'to' => ['x@dest.com'], 'subject' => 's', 'text' => 't',
            'attachments' => [['filename' => 'invoice.pdf', 'upload_id' => $upload->id]],
        ])->assertJsonPath('result.isError', false);

        $meta = $this->user->sendLogs()->first()->attachments[0];
        $this->assertSame('invoice.pdf', $meta['filename']);
        $this->assertSame(strlen("%PDF-1.4\n%test\n"), $meta['size']);
    }

    public function test_a_presigned_put_lands_and_get_upload_finalizes_it(): void
    {
        $upload = $this->createUpload('notes.txt');

        // What a PUT to put_url does: the object appears under the key.
        app('uploads.disk')->put($upload->storage_key, 'hello');

        $this->use('get_upload', ['upload_id' => $upload->id])
            ->assertJsonPath('result.structuredContent.status', 'ready')
            ->assertJsonPath('result.structuredContent.size', 5);
    }

    public function test_an_upload_overwritten_after_it_went_ready_is_refused_and_removed(): void
    {
        // A presigned PUT stays valid after the upload is ready; a second PUT
        // (up to S3's 5 GB) must never be read whole or sent.
        $this->verifiedDomain($this->user);
        $upload = $this->createUpload('notes.txt');
        app('uploads.disk')->put($upload->storage_key, 'hello');
        $this->use('get_upload', ['upload_id' => $upload->id])->assertJsonPath('result.structuredContent.status', 'ready');

        app('uploads.disk')->put($upload->storage_key, str_repeat('x', 4096));

        $this->use('send_email', [
            'from' => 'a@example.com', 'to' => ['x@dest.com'], 'subject' => 's', 'text' => 't',
            'attachments' => [['filename' => 'notes.txt', 'upload_id' => $upload->id]],
        ])->assertJsonPath('result.isError', true)->assertSee('changed after it was uploaded');

        $this->assertNull(Upload::find($upload->id));
        $this->assertFalse(app('uploads.disk')->exists($upload->storage_key));
    }

    public function test_a_same_size_overwrite_is_caught_by_the_checksum(): void
    {
        $this->verifiedDomain($this->user);
        $upload = $this->createUpload('notes.txt');
        app('uploads.disk')->put($upload->storage_key, 'hello');
        $this->use('get_upload', ['upload_id' => $upload->id])->assertJsonPath('result.structuredContent.status', 'ready');

        app('uploads.disk')->put($upload->storage_key, 'HELLO');

        $this->use('send_email', [
            'from' => 'a@example.com', 'to' => ['x@dest.com'], 'subject' => 's', 'text' => 't',
            'attachments' => [['filename' => 'notes.txt', 'upload_id' => $upload->id]],
        ])->assertJsonPath('result.isError', true)->assertSee('changed after it was uploaded');
        $this->assertSame(0, $this->user->sendLogs()->where('status', 'accepted')->count());
    }

    public function test_the_presigned_put_lives_at_most_fifteen_minutes(): void
    {
        $seen = null;
        app('uploads.disk')->buildTemporaryUploadUrlsUsing(function ($path, $expiration) use (&$seen) {
            $seen = $expiration;

            return ['url' => 'https://storage.test/'.$path, 'headers' => []];
        });

        $upload = $this->createUpload('notes.txt');

        $this->assertNotNull($seen);
        $this->assertTrue($seen->lte(now()->addMinutes(UploadStorage::PUT_WINDOW_MINUTES)->addSecond()));
        // The browser page keeps its own, longer window.
        $this->assertTrue($upload->token_expires_at->gt(now()->addMinutes(UploadStorage::PUT_WINDOW_MINUTES)));
    }

    public function test_an_image_is_an_attachment_that_expires_and_never_gets_a_public_url(): void
    {
        $this->verifiedDomain($this->user);
        // An old client still sending kind=image gets an attachment, not hosting.
        $id = $this->use('create_upload', ['filename' => 'banner.png', 'kind' => 'image'])
            ->json('result.structuredContent.upload_id');
        $upload = Upload::findOrFail($id);

        $this->post('/upload/'.$upload->token, [
            'file' => UploadedFile::fake()->createWithContent('banner.png', base64_decode(self::PNG)),
        ])->assertOk();

        $this->use('get_upload', ['upload_id' => $upload->id])
            ->assertJsonPath('result.structuredContent.kind', 'attachment')
            ->assertJsonPath('result.structuredContent.public_url', null);

        $fresh = $upload->fresh();
        $this->assertNull($fresh->public_key);
        $this->assertTrue($fresh->expires_at->between(now()->addDays(6), now()->addDays(8)));

        // Shown in the body as an inline cid: attachment.
        $this->use('send_email', [
            'from' => 'a@example.com', 'to' => ['x@dest.com'], 'subject' => 's', 'html' => '<img src="cid:banner">',
            'attachments' => [['filename' => 'banner.png', 'upload_id' => $upload->id, 'content_id' => 'banner']],
        ])->assertJsonPath('result.isError', false);
    }

    public function test_the_upload_tools_no_longer_offer_hosted_images(): void
    {
        $tools = collect($this->mcp($this->key, 'tools/list')->assertOk()->json('result.tools'))->keyBy('name');

        foreach (['create_upload', 'upload_from_url', 'show_upload_box'] as $name) {
            $this->assertArrayNotHasKey('kind', $tools[$name]['inputSchema']['properties'] ?? [], $name);
            $this->assertStringNotContainsString('public_url', $tools[$name]['description'], $name);
        }
    }

    public function test_legacy_hosted_images_still_serve(): void
    {
        $upload = $this->createUpload('old.png');
        app('uploads.disk')->put($upload->storage_key, base64_decode(self::PNG));
        $upload->forceFill([
            'kind' => 'image', 'status' => 'ready', 'size' => 70, 'content_type' => 'image/png',
            'public_key' => str_repeat('k', 40), 'expires_at' => null,
        ])->save();

        $this->get('/i/'.str_repeat('k', 40).'.png')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');
    }

    public function test_blocked_extensions_are_refused_at_create(): void
    {
        $this->use('create_upload', ['filename' => 'setup.exe'])
            ->assertJsonPath('result.isError', true)
            ->assertSee('not allowed');
        $this->assertSame(0, Upload::count());
    }

    public function test_another_account_cannot_use_or_read_the_upload(): void
    {
        $this->verifiedDomain($this->user);
        $upload = $this->createUpload('a.txt');
        app('uploads.disk')->put($upload->storage_key, 'secret');

        $other = User::factory()->create();
        [, $otherKey] = ApiKey::mint($other, 'agent');
        $this->verifiedDomain($other, 'other.com');

        $this->use('get_upload', ['upload_id' => $upload->id], $otherKey)->assertJsonPath('result.isError', true);
        $this->use('send_email', [
            'from' => 'a@other.com', 'to' => ['x@dest.com'], 'subject' => 's', 'text' => 't',
            'attachments' => [['filename' => 'a.txt', 'upload_id' => $upload->id]],
        ], $otherKey)->assertJsonPath('result.isError', true)->assertSee('upload_id is unknown');
    }

    public function test_chatgpt_files_are_sent_as_attachments_and_upload_from_url_stores_attachments(): void
    {
        $this->verifiedDomain($this->user);
        $this->app->instance(DnsLookup::class, new class extends DnsLookup
        {
            public function addresses(string $host): array
            {
                return $host === 'files.oaiusercontent.com' ? ['93.184.216.34'] : [];
            }
        });
        Http::fake([
            'https://files.oaiusercontent.com/doc*' => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']),
            'https://files.oaiusercontent.com/img*' => Http::response(base64_decode(self::PNG), 200, ['Content-Type' => 'image/png']),
        ]);

        $this->use('send_email', [
            'from' => 'a@example.com', 'to' => ['x@dest.com'], 'subject' => 's', 'text' => 't',
            'files' => [['download_url' => 'https://files.oaiusercontent.com/doc?sig=1', 'file_id' => 'file-1', 'filename' => 'quote.pdf']],
        ])->assertJsonPath('result.isError', false);
        $this->assertSame('quote.pdf', $this->user->sendLogs()->first()->attachments[0]['filename']);

        $this->use('upload_from_url', [
            'file' => ['download_url' => 'https://files.oaiusercontent.com/img?sig=2', 'file_id' => 'file-2'],
            'filename' => 'hero.png',
        ])->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.status', 'ready')
            ->assertJsonPath('result.structuredContent.kind', 'attachment')
            ->assertJsonPath('result.structuredContent.public_url', null)
            ->assertJsonPath('result.structuredContent.content_type', 'image/png');
    }

    public function test_tools_report_storage_used_and_available(): void
    {
        $this->use('get_account_overview')
            ->assertJsonPath('result.structuredContent.storage.limit_mb', 100)
            ->assertJsonPath('result.structuredContent.storage.full', false);

        $upload = $this->createUpload('a.txt');
        $this->post('/upload/'.$upload->token, ['file' => UploadedFile::fake()->createWithContent('a.txt', str_repeat('x', 1024 * 1024))]);

        $this->use('get_upload', ['upload_id' => $upload->id])
            ->assertJsonPath('result.structuredContent.storage.used_mb', 1)
            ->assertJsonPath('result.structuredContent.storage.available_mb', 99);

        // Full: the refusal tells the assistant what to do instead of retrying.
        Upload::whereKey($upload->id)->update(['size' => UploadStorage::HOLD_LIMIT_MB * 1024 * 1024]);
        $this->use('create_upload', ['filename' => 'b.txt', 'size' => 10])
            ->assertJsonPath('result.isError', true)
            ->assertSee('Attachment space is full');

        // Expired attachments no longer count.
        $this->travel(8)->days();
        $this->use('create_upload', ['filename' => 'c.txt', 'size' => 10])->assertJsonPath('result.isError', false);
    }

    public function test_prune_removes_every_upload_after_seven_days(): void
    {
        $attachment = $this->createUpload('a.txt');
        $this->post('/upload/'.$attachment->token, ['file' => UploadedFile::fake()->createWithContent('a.txt', 'x')]);
        $png = $this->createUpload('b.png');
        $this->post('/upload/'.$png->token, ['file' => UploadedFile::fake()->createWithContent('b.png', base64_decode(self::PNG))]);

        $this->travel(8)->days();
        $this->artisan('uploads:prune')->assertSuccessful();

        foreach ([$attachment, $png] as $upload) {
            $this->assertNull(Upload::find($upload->id));
            $this->assertFalse(app('uploads.disk')->exists($upload->storage_key));
        }
    }
}
