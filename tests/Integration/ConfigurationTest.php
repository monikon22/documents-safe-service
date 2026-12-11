<?php

namespace Tests\Integration;

use Tests\TestCase;

class ConfigurationTest extends TestCase
{
    public function test_documents_disk_is_private_and_throws_on_failure(): void
    {
        $disk = config('filesystems.disks.documents');

        $this->assertSame('local', $disk['driver']);
        $this->assertSame(storage_path('app/private'), $disk['root']);
        $this->assertSame('private', $disk['visibility']);
        $this->assertTrue($disk['throw']);
        $this->assertSame('documents', config('documents.disk'));
    }

    public function test_documents_settings_are_defined(): void
    {
        $keys = [
            'disk', 'upload_max_bytes', 'retention_seconds', 'per_page', 'cleanup_batch_size',
            'outbox_batch_size', 'upload_rate_limit_per_minute', 'delete_rate_limit_per_minute',
            'docx_max_entries',
            'docx_max_uncompressed_bytes', 'testing_endpoints', 'notification_email',
        ];

        foreach ($keys as $key) {
            $this->assertArrayHasKey($key, config('documents'), "Missing documents.$key");
        }

        $this->assertSame(10 * 1024 * 1024, config('documents.upload_max_bytes'));
        $this->assertSame(86400, config('documents.retention_seconds'));
        $this->assertFalse(config('documents.testing_endpoints'));
    }

    public function test_rabbitmq_connection_reroutes_failed_jobs(): void
    {
        $connection = config('queue.connections.rabbitmq');

        $this->assertSame('rabbitmq', $connection['driver']);
        $this->assertSame('notifications', $connection['queue']);
        $this->assertTrue($connection['options']['queue']['reroute_failed']);
        $this->assertSame('%s.failed', $connection['options']['queue']['failed_routing_key']);
        $this->assertSame(30, $connection['options']['heartbeat']);
        $this->assertSame('database-uuids', config('queue.failed.driver'));
    }

    public function test_runtime_defaults(): void
    {
        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('predis', config('database.redis.client'));
        $this->assertSame('stderr', config('logging.default'));
        $this->assertSame('frankenphp', config('octane.server'));
        $this->assertSame(500, config('octane.max_requests'));
    }
}
