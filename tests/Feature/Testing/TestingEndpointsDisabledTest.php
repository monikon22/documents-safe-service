<?php

namespace Tests\Feature\Testing;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TestingEndpointsDisabledTest extends TestCase
{
    use BootsWithTestingEndpointSettings;

    protected function endpointsEnabled(): bool
    {
        return false;
    }

    protected function environmentName(): string
    {
        return 'staging';
    }

    public function test_routes_are_absent_when_the_flag_is_off(): void
    {
        $this->assertFalse(Route::has('testing.cleanup'));
        $this->assertFalse(Route::has('testing.documents.expire'));

        $this->postJson('/_testing/cleanup')->assertNotFound();
        $this->postJson('/_testing/documents/01kc00000000000000000000zz/expire')->assertNotFound();
    }
}
