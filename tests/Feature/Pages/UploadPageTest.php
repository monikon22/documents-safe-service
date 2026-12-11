<?php

namespace Tests\Feature\Pages;

class UploadPageTest extends PageTestCase
{
    public function test_upload_page_renders_the_form_and_feedback_areas(): void
    {
        $response = $this->get(route('documents.upload'));

        $response->assertOk();
        $this->assertLayout($response);
        $this->assertSeeTestIds($response, [
            'upload-form',
            'upload-input',
            'upload-submit',
            'upload-progress',
            'upload-success',
            'upload-error',
        ]);
        $response->assertSee('accept=".pdf,.docx"', false);
        $response->assertSee('data-page="upload"', false);
    }

    public function test_upload_page_exposes_the_configured_limits(): void
    {
        config([
            'documents.upload_max_bytes' => 5242880,
            'documents.retention_seconds' => 3600,
        ]);

        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('data-upload-max-bytes="5242880"', false);
        $response->assertSee('data-retention-seconds="3600"', false);
        $response->assertSee('Up to 5 MB', false);
        $response->assertSee('1 hour', false);
    }

    public function test_upload_progress_bar_starts_hidden_at_zero(): void
    {
        $this->get('/')->assertSee('aria-valuenow="0"', false);
    }

    public function test_navigation_marks_the_upload_page_as_active(): void
    {
        $this->get('/')
            ->assertSee('href="'.route('documents.index').'"', false)
            ->assertSee('aria-current="page"', false);
    }
}
