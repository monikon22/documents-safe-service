<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthCheckTest extends TestCase
{
    public function test_liveness_endpoint_is_enabled(): void
    {
        $this->get('/up')->assertOk();
    }
}
