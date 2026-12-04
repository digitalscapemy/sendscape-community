<?php

namespace Tests\Feature\Mcp;

use App\Models\Domain;
use App\Models\User;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Base for MCP tests. Resolving the Passport `api` guard builds the OAuth
 * resource server, which needs signing keys; an ephemeral in-memory keypair
 * (the same inline-PEM shape prod uses via PASSPORT_*_KEY) keeps the tests
 * off storage/oauth-*.key, which is gitignored. 
 */
abstract class McpTestCase extends TestCase
{
    use RefreshDatabase;

    /** @var array{0:string,1:string}|null */
    private static ?array $keys = null;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();

        [$private, $public] = self::$keys ??= $this->generateKeys();
        config(['passport.private_key' => $private, 'passport.public_key' => $public]);

        $this->app->instance(SesClient::class, new class extends SesClient
        {
            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                return 'fake-message-id';
            }
        });
    }

    /** @return array{0:string,1:string} */
    private function generateKeys(): array
    {
        // Windows: openssl_pkey_new needs the bundled openssl.cnf passed
        // explicitly (same gotcha as domain-connect:keys).
        $config = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $cnf = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        if (PHP_OS_FAMILY === 'Windows' && is_file($cnf)) {
            $config['config'] = str_replace('\\', '/', $cnf);
        }

        $key = openssl_pkey_new($config);
        openssl_pkey_export($key, $private, null, $config);

        return [$private, openssl_pkey_get_details($key)['key']];
    }

    protected function verifiedDomain(User $user, string $name = 'example.com'): Domain
    {
        return Domain::create([
            'user_id' => $user->id, 'domain' => $name, 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
    }

    /** One JSON-RPC call to /mcp with a bearer token, as a real client sends it. */
    protected function mcp(string $token, string $method, array $params = []): TestResponse
    {
        app('auth')->forgetGuards();
        $this->flushHeaders();

        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params,
        ], ['Authorization' => "Bearer {$token}"]);
    }

    /** @return list<string> */
    protected function toolNames(string $token): array
    {
        return collect($this->mcp($token, 'tools/list')->assertOk()->json('result.tools'))->pluck('name')->all();
    }

    protected function callTool(string $token, string $name, array $arguments = []): TestResponse
    {
        return $this->mcp($token, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
    }
}
