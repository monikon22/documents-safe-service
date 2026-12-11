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
}
