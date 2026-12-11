<?php

namespace Tests\Feature\Pages;

class NotFoundPageTest extends PageTestCase
{
    public function test_unknown_url_renders_the_custom_404_page_with_the_layout(): void
    {
        $response = $this->get('/no-such-page');

        $response->assertNotFound();
        $response->assertSee('Page not found');
        $response->assertSee('data-testid="not-found"', false);
        $this->assertLayout($response);
    }
}
