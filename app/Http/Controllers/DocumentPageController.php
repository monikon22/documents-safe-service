<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;

class DocumentPageController extends Controller
{
    public function upload(): View
    {
        return view('documents.upload', [
            'uploadMaxBytes' => (int) config('documents.upload_max_bytes'),
            'retentionSeconds' => (int) config('documents.retention_seconds'),
        ]);
    }

    public function index(): View
    {
        return view('documents.index', [
            'perPage' => (int) config('documents.per_page'),
            'retentionSeconds' => (int) config('documents.retention_seconds'),
        ]);
    }
}
