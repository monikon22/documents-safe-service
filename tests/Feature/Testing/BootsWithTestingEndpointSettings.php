<?php

namespace Tests\Feature\Testing;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;

/**
 * The /_testing routes are registered while the application boots, so the
 * flag and the environment have to be in place before that: config() calls
 * inside a test run too late. This boots the application with the settings
 * of the using class.
 */
trait BootsWithTestingEndpointSettings
{
    abstract protected function endpointsEnabled(): bool;

    abstract protected function environmentName(): string;

    public function createApplication()
    {
        $app = require Application::inferBasePath().'/bootstrap/app.php';

        $this->traitsUsedByTest = class_uses_recursive(static::class);

        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
            $app['config']->set('documents.testing_endpoints', $this->endpointsEnabled());
            $app['env'] = $this->environmentName();
        });

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
