<?php

namespace Tests\Feature\Pages;

class DocumentsPageTest extends PageTestCase
{
    public function test_documents_page_renders_all_states_and_prototypes(): void
    {
        $response = $this->get(route('documents.index'));

        $response->assertOk();
        $this->assertLayout($response);
        $this->assertSeeTestIds($response, [
            'documents-loading',
            'documents-empty',
            'documents-error',
            'documents-retry',
            'documents-table',
            'documents-pagination',
            'documents-alert',
            'document-row',
            'document-name',
            'document-type',
            'document-size',
            'document-uploaded-at',
            'document-expires-at',
            'document-remaining',
            'document-delete',
            'delete-modal',
            'delete-confirm',
            'delete-cancel',
        ]);
        $response->assertSee('data-page="documents"', false);
    }

    public function test_documents_page_exposes_the_configured_values(): void
    {
        config([
            'documents.per_page' => 25,
            'documents.retention_seconds' => 7200,
        ]);

        $this->get('/documents')
            ->assertOk()
            ->assertSee('data-per-page="25"', false)
            ->assertSee('data-retention-seconds="7200"', false)
            ->assertSee('2 hours', false);
    }

    public function test_documents_page_does_not_use_blocking_browser_dialogs(): void
    {
        $this->get('/documents')
            ->assertDontSee('confirm(', false)
            ->assertDontSee('onclick=', false);
    }
}
