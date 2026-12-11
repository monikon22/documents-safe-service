@extends('layouts.app')

@section('title', 'Documents')

@section('content')
    <div data-page="documents"
         data-per-page="{{ $perPage }}"
         data-retention-seconds="{{ $retentionSeconds }}">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <h1 class="h3 mb-0" tabindex="-1" data-role="heading">Documents</h1>
            <a class="btn btn-outline-primary btn-sm" href="{{ route('documents.upload') }}">Upload another file</a>
        </div>

        <div aria-live="polite" aria-atomic="true">
            <div class="alert d-none" data-testid="documents-alert" role="status" tabindex="-1">
                <span data-role="alert-text"></span>
            </div>
        </div>

        <div class="text-center py-5" data-testid="documents-loading">
            <div class="spinner-border text-primary" role="status">
                <span class="visually-hidden">Loading documents...</span>
            </div>
        </div>

        <div class="card shadow-sm d-none" data-testid="documents-empty">
            <div class="card-body text-center py-5">
                <p class="h5">No documents yet</p>
                <p class="text-body-secondary">Uploaded files will show up here.</p>
                <a class="btn btn-primary" href="{{ route('documents.upload') }}">Upload a file</a>
            </div>
        </div>

        <div class="alert alert-danger d-none" data-testid="documents-error" role="alert">
            <p class="mb-2" data-role="error-message"></p>
            <button type="button" class="btn btn-outline-danger btn-sm" data-testid="documents-retry">Try again</button>
        </div>

        <div class="card shadow-sm d-none" data-role="table-wrap">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 documents-table" data-testid="documents-table">
                    <thead>
                        <tr>
                            <th scope="col">Name</th>
                            <th scope="col">Type</th>
                            <th scope="col">Size</th>
                            <th scope="col">Uploaded</th>
                            <th scope="col">Expires</th>
                            <th scope="col">Time left</th>
                            <th scope="col"><span class="visually-hidden">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody data-role="rows"></tbody>
                </table>
            </div>
        </div>

        <nav class="mt-3 d-none" aria-label="Documents pages" data-role="pagination-nav">
            <ul class="pagination justify-content-center flex-wrap mb-0" data-testid="documents-pagination"></ul>
        </nav>

        <template data-role="row-template">
            <tr data-testid="document-row">
                <td data-label="Name" class="text-break" data-testid="document-name"></td>
                <td data-label="Type" data-testid="document-type"><span class="badge"></span></td>
                <td data-label="Size" class="text-nowrap" data-testid="document-size"></td>
                <td data-label="Uploaded" class="text-nowrap" data-testid="document-uploaded-at"></td>
                <td data-label="Expires" class="text-nowrap" data-testid="document-expires-at"></td>
                <td data-label="Time left" class="text-nowrap" data-testid="document-remaining"></td>
                <td data-label="" class="text-end">
                    <button type="button" class="btn btn-outline-danger btn-sm" data-testid="document-delete">Delete</button>
                </td>
            </tr>
        </template>

        <div class="modal fade" id="delete-modal" data-testid="delete-modal" tabindex="-1"
             aria-labelledby="delete-modal-title" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 class="modal-title h5" id="delete-modal-title">Delete document?</h2>
                    </div>
                    <div class="modal-body">
                        <p class="mb-0">
                            <strong class="text-break" data-role="delete-name"></strong>
                            will be permanently deleted. This cannot be undone.
                        </p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-testid="delete-cancel"
                                data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-danger" data-testid="delete-confirm">
                            <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>
                            Delete
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
