<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <title>@yield('title') | {{ config('app.name') }}</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="d-flex flex-column min-vh-100 bg-body-tertiary">
        <a class="visually-hidden-focusable" href="#main-content">Skip to content</a>

        <nav class="navbar navbar-expand-md bg-body border-bottom">
            <div class="container">
                <a class="navbar-brand fw-semibold" href="{{ route('documents.upload') }}">{{ config('app.name') }}</a>
                <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#main-nav"
                        aria-controls="main-nav" aria-expanded="false" aria-label="Toggle navigation">
                    <span class="navbar-toggler-icon"></span>
                </button>
                <div class="collapse navbar-collapse" id="main-nav">
                    <ul class="navbar-nav ms-auto">
                        <li class="nav-item">
                            <a data-testid="nav-upload" href="{{ route('documents.upload') }}"
                               @class(['nav-link', 'active' => request()->routeIs('documents.upload')])
                               @if (request()->routeIs('documents.upload')) aria-current="page" @endif>Upload</a>
                        </li>
                        <li class="nav-item">
                            <a data-testid="nav-documents" href="{{ route('documents.index') }}"
                               @class(['nav-link', 'active' => request()->routeIs('documents.index')])
                               @if (request()->routeIs('documents.index')) aria-current="page" @endif>Documents</a>
                        </li>
                    </ul>
                </div>
            </div>
        </nav>

        <main id="main-content" class="container flex-grow-1 py-4 py-md-5">
            @yield('content')
        </main>

        <footer class="border-top bg-body py-3 text-body-secondary small">
            <div class="container">
                Uploaded files are kept for
                {{ \Carbon\CarbonInterval::seconds((int) config('documents.retention_seconds'))->cascade()->forHumans() }}
                and then deleted automatically.
            </div>
        </footer>
    </body>
</html>
