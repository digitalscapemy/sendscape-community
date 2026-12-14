<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * UseEdgeClientIp: with CLIENT_IP_EDGE_SECRET set, CF-Connecting-IP from an
 * internal peer is believed ONLY when the edge's secret header matches - a
 * client reaching the origin directly through Traefik (also an internal
 * peer) cannot pick the IP every limiter keys on. Unset keeps the legacy
 * behaviour so production is unchanged until the Transform Rule exists.
 */
class EdgeClientIpSecretTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_test/client-ip', fn (Request $request) => response()->json([
            'ip' => $request->ip(),
            'secret_header' => $request->headers->get('X-Edge-Secret'),
        ]));
    }

    protected function probe(array $headers)
    {
        return $this->getJson('/_test/client-ip', $headers);
    }

    public function test_without_a_configured_secret_the_internal_peer_is_believed(): void
    {
        config(['security.client_ip.edge_secret' => '']);

        $this->probe([
            'REMOTE_ADDR' => '10.11.0.9',
            'X-Forwarded-For' => '172.70.1.1, 10.11.0.6',
            'CF-Connecting-IP' => '203.0.113.50',
        ])->assertJson(['ip' => '203.0.113.50']);
    }

    public function test_with_a_secret_a_request_without_it_cannot_claim_an_ip(): void
    {
        config(['security.client_ip.edge_secret' => 'edge-s3cret']);

        // Traefik recorded the real client (198.51.100.7) after the
        // client-supplied entry; only that appended hop is believed.
        $this->probe([
            'REMOTE_ADDR' => '10.11.0.9',
            'X-Forwarded-For' => '1.2.3.4, 198.51.100.7',
            'CF-Connecting-IP' => '1.2.3.4',
        ])->assertJson(['ip' => '198.51.100.7']);

        // No outside hop recorded at all: the internal peer itself.
        $this->probe([
            'REMOTE_ADDR' => '10.11.0.9',
            'CF-Connecting-IP' => '1.2.3.4',
        ])->assertJson(['ip' => '10.11.0.9']);

        $this->probe([
            'REMOTE_ADDR' => '10.11.0.9',
            'CF-Connecting-IP' => '1.2.3.4',
            'X-Edge-Secret' => 'wrong',
        ])->assertJson(['ip' => '10.11.0.9']);
    }

    public function test_with_the_right_secret_the_edge_header_is_honoured_and_stripped(): void
    {
        config(['security.client_ip.edge_secret' => 'edge-s3cret']);

        $this->probe([
            'REMOTE_ADDR' => '10.11.0.9',
            'X-Forwarded-For' => '172.70.1.1, 10.11.0.6',
            'CF-Connecting-IP' => '203.0.113.50',
            'X-Edge-Secret' => 'edge-s3cret',
        ])->assertJson(['ip' => '203.0.113.50', 'secret_header' => null]);
    }

    /**
     * Production shape: the image's nginx (serversideup TRUSTED_PROXY=
     * cloudflare) has ALREADY copied the forged CF-Connecting-IP into
     * REMOTE_ADDR, so PHP sees a "public peer". Without the secret the
     * forged value must still lose to the hop Traefik appended.
     */
    public function test_a_forged_header_nginx_copied_into_remote_addr_is_not_believed(): void
    {
        config(['security.client_ip.edge_secret' => 'edge-s3cret']);

        $this->probe([
            'REMOTE_ADDR' => '1.2.3.4',
            'CF-Connecting-IP' => '1.2.3.4',
            'X-Forwarded-For' => '1.2.3.4, 198.51.100.7',
        ])->assertJson(['ip' => '198.51.100.7']);

        // A forged PRIVATE address (e.g. the SMTP daemon's) is not kept either.
        $this->probe([
            'REMOTE_ADDR' => '10.11.0.20',
            'CF-Connecting-IP' => '10.11.0.20',
            'X-Forwarded-For' => '198.51.100.7, 10.11.0.6',
        ])->assertJson(['ip' => '198.51.100.7']);
    }

    public function test_a_public_peer_is_unaffected_by_the_secret(): void
    {
        config(['security.client_ip.edge_secret' => 'edge-s3cret']);

        $this->probe([
            'REMOTE_ADDR' => '198.51.100.99',
            'CF-Connecting-IP' => '1.2.3.4',
            'X-Forwarded-For' => '1.2.3.4',
        ])->assertJson(['ip' => '198.51.100.99']);
    }
}
