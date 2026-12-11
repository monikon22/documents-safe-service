<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDocumentRequest;
use App\Http\Resources\DocumentResource;
use App\Services\Documents\DocumentUploadService;
use Illuminate\Http\JsonResponse;

class DocumentController extends Controller
{
    public function store(StoreDocumentRequest $request, DocumentUploadService $uploads): JsonResponse
    {
        $document = $uploads->store($request->file('file'), $request->detectedType());

        return (new DocumentResource($document))->response()->setStatusCode(201);
    }
}
