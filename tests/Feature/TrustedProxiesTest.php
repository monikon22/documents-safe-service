<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TrustedProxiesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_proxy-probe', fn (Request $request) => [
            'ip' => $request->ip(),
            'scheme' => $request->getScheme(),
            'host' => $request->getHost(),
            'port' => $request->getPort(),
        ]);
    }

    public function test_forwarded_headers_are_honoured_for_trusted_proxy(): void
    {
        $this->forwardedRequest('172.20.0.5')
            ->assertOk()
            ->assertExactJson(['ip' => '203.0.113.9', 'scheme' => 'https', 'host' => 'docs.example.test', 'port' => 8443]);
    }

    public function test_forwarded_headers_are_ignored_for_untrusted_client(): void
    {
        $this->forwardedRequest('203.0.113.50')
            ->assertOk()
            ->assertJsonPath('ip', '203.0.113.50')
            ->assertJsonPath('scheme', 'http')
            ->assertJsonPath('host', 'localhost');
    }

    private function forwardedRequest(string $remoteAddr): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $remoteAddr])->get('/_proxy-probe', [
            'X-Forwarded-For' => '203.0.113.9',
            'X-Forwarded-Host' => 'docs.example.test',
            'X-Forwarded-Port' => '8443',
            'X-Forwarded-Proto' => 'https',
        ]);
    }
}
