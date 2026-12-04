<?php

namespace App\Console\Commands;

use App\Support\Brand;
use Illuminate\Console\Command;

/**
 * One-time setup for Domain Connect URL signing: generates an RSA keypair and
 * prints the env value plus the public-key TXT records to publish at
 * {key_id}.sendscape.ai. Prints only - stores nothing.
 */
class DomainConnectKeys extends Command
{
    protected $signature = 'domain-connect:keys';

    protected $description = 'Generate the Domain Connect signing keypair (env value + public-key TXT records)';

    public function handle(): int
    {
        $args = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];

        $key = openssl_pkey_new($args);

        // Windows PHP does not locate its bundled openssl.cnf on its own;
        // point at it explicitly (forward slashes required) and retry.
        if ($key === false) {
            $cnf = str_replace('\\', '/', dirname(PHP_BINARY)).'/extras/ssl/openssl.cnf';

            if (is_file($cnf)) {
                $args['config'] = $cnf;
                $key = openssl_pkey_new($args);
            }
        }

        if ($key === false || ! openssl_pkey_export($key, $privatePem, null, $args)) {
            $this->error('OpenSSL could not generate an RSA keypair.');

            return self::FAILURE;
        }

        $publicPem = openssl_pkey_get_details($key)['key'];

        // TXT strings max out at 255 chars; the spec splits long keys across
        // multiple "p=N,a=RS256,d=<chunk>" records reassembled in order.
        $publicBase64 = preg_replace('/\s+|-----(BEGIN|END) PUBLIC KEY-----/', '', $publicPem);
        $chunks = str_split($publicBase64, 200);

        $keyId = config('services.domain_connect.key_id');

        $this->info('Add to the backend .env (prod: EasyPanel env):');
        $this->newLine();
        $this->line('DOMAIN_CONNECT_PRIVATE_KEY='.base64_encode($privatePem));
        $this->newLine();
        $this->info("Publish at {$keyId}.".config('services.domain_connect.provider_id').' (your DNS zone, DNS only) - one TXT record per line:');
        $this->newLine();

        foreach ($chunks as $i => $chunk) {
            $this->line(sprintf('p=%d,a=RS256,d=%s', $i + 1, $chunk));
        }

        $this->newLine();
        $this->warn('Shown once - the private key is not stored anywhere.');

        return self::SUCCESS;
    }
}
