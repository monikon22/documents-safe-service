<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Uploaded files must never be reachable over HTTP.
 */
class StorageNotServedTest extends TestCase
{
    public function test_no_disk_is_served_over_http(): void
    {
        foreach (config('filesystems.disks') as $name => $disk) {
            $this->assertFalse($disk['serve'] ?? false, "Disk [$name] must not be served.");
        }
    }

    public function test_storage_urls_are_plain_404s(): void
    {
        $this->get('/storage/x')->assertNotFound();
        $this->get('/storage/documents/2026/12/x.pdf')->assertNotFound();
        $this->put('/storage/x')->assertStatus(404);
    }
}
