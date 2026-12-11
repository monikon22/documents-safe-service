@extends('layouts.app')

@section('title', 'Page not found')

@section('content')
    <div class="text-center py-5" data-testid="not-found">
        <p class="display-1 fw-bold text-body-secondary mb-0">404</p>
        <h1 class="h3 mb-3">Page not found</h1>
        <p class="text-body-secondary">The page you are looking for does not exist.</p>
        <a class="btn btn-primary" href="{{ route('documents.upload') }}">Back to upload</a>
    </div>
@endsection
