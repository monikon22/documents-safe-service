<?php

namespace Tests\Feature\Pages;

use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Renders pages against a fixture Vite manifest in a temporary public path,
 * so the tests do not depend on a real `npm run build` and never touch
 * public/build.
 */
abstract class PageTestCase extends TestCase
{
    private string $publicPath;

    protected function setUp(): void
    {
        parent::setUp();

        // Page rendering starts a session, which needs an encryption key even without a .env file.
        if (empty(config('app.key'))) {
            config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        }

        $this->publicPath = sys_get_temp_dir().'/ds-pages-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->publicPath.'/build');
        File::put($this->publicPath.'/build/manifest.json', (string) json_encode([
            'resources/css/app.css' => [
                'file' => 'assets/app-test.css',
                'src' => 'resources/css/app.css',
                'isEntry' => true,
            ],
            'resources/js/app.js' => [
                'file' => 'assets/app-test.js',
                'src' => 'resources/js/app.js',
                'isEntry' => true,
            ],
        ]));

        $this->app->usePublicPath($this->publicPath);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->publicPath);

        parent::tearDown();
    }

    /**
     * @param  list<string>  $testIds
     */
    protected function assertSeeTestIds(TestResponse $response, array $testIds): void
    {
        foreach ($testIds as $testId) {
            $response->assertSee('data-testid="'.$testId.'"', false);
        }
    }

    protected function assertLayout(TestResponse $response): void
    {
        $response->assertSee('<meta name="csrf-token" content="', false);
        $response->assertSee('/build/assets/app-test.css', false);
        $response->assertSee('/build/assets/app-test.js', false);
        $this->assertSeeTestIds($response, ['nav-upload', 'nav-documents']);
    }
}
