@extends('layouts.app')

@section('title', 'Upload')

@section('content')
    <div data-page="upload"
         data-upload-max-bytes="{{ $uploadMaxBytes }}"
         data-retention-seconds="{{ $retentionSeconds }}"
         class="mx-auto" style="max-width: 40rem;">
        <h1 class="h3 mb-3">Upload a document</h1>

        <div class="card shadow-sm">
            <div class="card-body p-4">
                <form data-testid="upload-form" action="{{ route('documents.upload') }}" method="post"
                      enctype="multipart/form-data" novalidate>
                    <div class="dropzone rounded-3 p-4 text-center mb-3" data-role="dropzone">
                        <label for="upload-file" class="form-label fw-semibold">Choose a PDF or DOCX file</label>
                        <input id="upload-file" name="file" type="file" class="form-control"
                               data-testid="upload-input" accept=".pdf,.docx" aria-describedby="upload-hint">
                        <p id="upload-hint" class="form-text mb-0 mt-2">
                            or drag and drop it here. Up to {{ \Illuminate\Support\Number::fileSize($uploadMaxBytes, precision: 0, maxPrecision: 1) }}.
                        </p>
                        <p class="mt-2 mb-0 text-break d-none" data-role="selected"></p>
                    </div>

                    <div class="progress mb-3 d-none" data-testid="upload-progress" role="progressbar"
                         aria-label="Upload progress" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100">
                        <div class="progress-bar" style="width: 0%">0%</div>
                    </div>

                    <button type="submit" class="btn btn-primary" data-testid="upload-submit">
                        <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>
                        <span data-role="submit-label">Upload</span>
                    </button>
                </form>
            </div>
        </div>

        <div class="mt-3" aria-live="polite" aria-atomic="true">
            <div class="alert alert-success d-none mb-0" data-testid="upload-success" tabindex="-1">
                <p class="fw-semibold mb-1">File uploaded</p>
                <dl class="row mb-2">
                    <dt class="col-sm-3">Name</dt>
                    <dd class="col-sm-9 mb-1 text-break" data-role="name"></dd>
                    <dt class="col-sm-3">Size</dt>
                    <dd class="col-sm-9 mb-1" data-role="size"></dd>
                    <dt class="col-sm-3">Expires</dt>
                    <dd class="col-sm-9 mb-0" data-role="expires"></dd>
                </dl>
                <a class="alert-link" href="{{ route('documents.index') }}">Go to your documents</a>
            </div>
            <div class="alert alert-danger d-none mb-0" data-testid="upload-error" tabindex="-1">
                <p class="fw-semibold mb-1">The file was not uploaded</p>
                <ul class="mb-0 ps-3" data-role="messages"></ul>
            </div>
        </div>
    </div>
@endsection
