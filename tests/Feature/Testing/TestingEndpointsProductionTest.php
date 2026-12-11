<?php

namespace Tests\Feature\Testing;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TestingEndpointsProductionTest extends TestCase
{
    use BootsWithTestingEndpointSettings;

    protected function endpointsEnabled(): bool
    {
        return true;
    }

    protected function environmentName(): string
    {
        return 'production';
    }

    public function test_routes_are_absent_in_production_even_with_the_flag_on(): void
    {
        $this->assertTrue(config('documents.testing_endpoints'));
        $this->assertTrue($this->app->environment('production'));

        $this->assertFalse(Route::has('testing.cleanup'));
        $this->assertFalse(Route::has('testing.documents.expire'));

        $this->postJson('/_testing/cleanup')->assertNotFound();
        $this->postJson('/_testing/documents/01kc00000000000000000000zz/expire')->assertNotFound();
    }
}
