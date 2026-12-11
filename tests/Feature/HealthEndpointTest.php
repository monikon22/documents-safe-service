<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Needs the real MySQL and Redis of the test stack (see `make test-integration`).
 */
class HealthEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The documents volume is not part of the test image.
        config(['filesystems.disks.documents.root' => sys_get_temp_dir()]);
        Storage::purge('documents');
    }

    public function test_reports_ok_when_every_dependency_works(): void
    {
        $this->getJson('/health')
            ->assertOk()
            ->assertExactJson([
                'status' => 'ok',
                'checks' => ['database' => 'ok', 'redis' => 'ok', 'storage' => 'ok'],
            ])
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeaderMissing('Set-Cookie');
    }

    public function test_reports_503_when_redis_is_unreachable(): void
    {
        config(['database.redis.default.host' => '127.0.0.1', 'database.redis.default.port' => 1]);
        Redis::purge();

        $response = $this->getJson('/health')
            ->assertStatus(503)
            ->assertExactJson([
                'status' => 'unavailable',
                'checks' => ['database' => 'ok', 'redis' => 'fail', 'storage' => 'ok'],
            ]);

        $this->assertStringNotContainsString('127.0.0.1', $response->getContent());
    }

    public function test_reports_503_when_database_is_unreachable(): void
    {
        $connection = config('database.default');
        $this->assertSame('mysql', $connection, 'Run this test against the MySQL of the test stack.');

        config(["database.connections.$connection.host" => '127.0.0.1', "database.connections.$connection.port" => 1]);
        DB::purge($connection);

        $this->getJson('/health')
            ->assertStatus(503)
            ->assertExactJson([
                'status' => 'unavailable',
                'checks' => ['database' => 'fail', 'redis' => 'ok', 'storage' => 'ok'],
            ]);
    }

    public function test_reports_503_when_storage_is_not_writable(): void
    {
        config(['filesystems.disks.documents.root' => '/nonexistent/documents']);
        Storage::purge('documents');

        $this->getJson('/health')
            ->assertStatus(503)
            ->assertExactJson([
                'status' => 'unavailable',
                'checks' => ['database' => 'ok', 'redis' => 'ok', 'storage' => 'fail'],
            ]);
    }
}
