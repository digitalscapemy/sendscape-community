<?php

namespace Tests\Feature\Mcp;

use App\Models\ApiKey;
use App\Models\Upload;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The in-chat upload box (show_upload_box -> ui://sendscape/upload-box): an
 * MCP App the host renders in the chat, which uploads through create_upload +
 * POST /upload/{token}/direct. This is how a file reaches Sendscape from
 * claude.ai, where chat attachments never reach a tool.
 */
class McpUploadBoxTest extends McpTestCase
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

    private function createUpload(string $filename): Upload
    {
        $id = $this->callTool($this->key, 'create_upload', ['filename' => $filename])
            ->assertOk()->json('result.structuredContent.upload_id');

        return Upload::findOrFail($id);
    }

    public function test_the_tool_links_to_the_upload_box_resource(): void
    {
        $tool = collect($this->mcp($this->key, 'tools/list')->assertOk()->json('result.tools'))
            ->firstWhere('name', 'show_upload_box');

        $this->assertNotNull($tool);
        $this->assertSame('ui://sendscape/upload-box', $tool['_meta']['ui']['resourceUri']);
    }

    public function test_the_server_advertises_and_serves_the_box(): void
    {
        $list = $this->mcp($this->key, 'resources/list')->assertOk()->json('result.resources');
        $this->assertContains('ui://sendscape/upload-box', array_column($list, 'uri'));

        $read = $this->mcp($this->key, 'resources/read', ['uri' => 'ui://sendscape/upload-box'])->assertOk();
        $content = $read->json('result.contents.0');

        $this->assertSame('text/html;profile=mcp-app', $content['mimeType']);
        $this->assertStringContainsString('createMcpApp', $content['text']);
        $this->assertStringContainsString('direct_upload_url', $content['text']);

        // The box may only talk to our API host, and carries no host-specific domain.
        $ui = $content['_meta']['ui'];
        $this->assertSame([rtrim(config('app.url'), '/')], $ui['csp']['connectDomains']);
        $this->assertArrayNotHasKey('domain', $ui);
    }

    public function test_show_upload_box_returns_the_limits(): void
    {
        $this->callTool($this->key, 'show_upload_box', [])
            ->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.max_mb', 10)
            ->assertJsonPath('result.structuredContent.storage.limit_mb', 100);

        $this->assertSame(0, Upload::count(), 'Showing the box creates no upload.');
    }

    public function test_direct_upload_fills_the_upload_as_json_with_cors(): void
    {
        $upload = $this->createUpload('banner.png');
        $this->assertStringEndsWith('/upload/'.$upload->token.'/direct', $upload->directUploadUrl());

        $this->withHeaders(['Origin' => 'https://abc123.claudemcpcontent.com'])
            ->post('/upload/'.$upload->token.'/direct', [
                'file' => UploadedFile::fake()->createWithContent('my-banner.png', base64_decode(self::PNG)),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('filename', 'my-banner.png')
            ->assertJsonPath('upload_id', $upload->id);

        $this->assertNull($upload->fresh()->publicUrl(), 'Uploads are attachments, never hosted images.');

        // Single use.
        $this->flushHeaders();
        $this->post('/upload/'.$upload->token.'/direct', [
            'file' => UploadedFile::fake()->createWithContent('again.png', base64_decode(self::PNG)),
        ])->assertNotFound()->assertJsonStructure(['error']);
    }

    public function test_direct_upload_refusals_answer_in_json(): void
    {
        $upload = $this->createUpload('setup.png');

        $this->post('/upload/'.$upload->token.'/direct', [
            'file' => UploadedFile::fake()->createWithContent('setup.png', "MZ\x90\x00".str_repeat("\x00", 60)."PE\x00\x00"),
        ])->assertStatus(422)->assertJsonStructure(['error']);

        $other = $this->createUpload('x.pdf');
        $this->post('/upload/'.$other->token.'/direct', [])->assertStatus(422)->assertJsonStructure(['error']);
    }

    public function test_the_cors_preflight_is_answered(): void
    {
        $upload = $this->createUpload('a.pdf');

        $this->call('OPTIONS', '/upload/'.$upload->token.'/direct', [], [], [], [
            'HTTP_ORIGIN' => 'https://abc123.claudemcpcontent.com',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_get_upload_without_an_id_lists_this_accounts_recent_uploads(): void
    {
        $mine = $this->createUpload('first.pdf');
        $this->travel(1)->seconds();
        $second = $this->createUpload('second.pdf');

        $stranger = User::factory()->create();
        [, $strangerKey] = ApiKey::mint($stranger, 'agent');
        $this->callTool($strangerKey, 'create_upload', ['filename' => 'theirs.pdf'])->assertOk();

        $old = $this->createUpload('old.pdf');
        $old->forceFill(['created_at' => now()->subHours(2)])->save();

        $uploads = $this->callTool($this->key, 'get_upload')
            ->assertOk()
            ->assertJsonPath('result.isError', false)
            ->json('result.structuredContent.uploads');

        $this->assertSame([$second->id, $mine->id], array_column($uploads, 'upload_id'));
    }
}
