<?php

namespace App\Http\Controllers;

use App\Enums\DeletionReason;
use App\Http\Requests\StoreDocumentRequest;
use App\Http\Resources\DocumentCollection;
use App\Http\Resources\DocumentResource;
use App\Models\Document;
use App\Services\Documents\DocumentDeletionService;
use App\Services\Documents\DocumentUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class DocumentController extends Controller
{
    public function index(): DocumentCollection
    {
        $documents = Document::query()
            ->active()
            ->orderByDesc('uploaded_at')
            ->orderByDesc('id')
            ->paginate((int) config('documents.per_page'));

        return new DocumentCollection($documents);
    }

    public function store(StoreDocumentRequest $request, DocumentUploadService $uploads): JsonResponse
    {
        $document = $uploads->store($request->file('file'), $request->detectedType());

        return (new DocumentResource($document))->response()->setStatusCode(201);
    }

    public function destroy(string $id, DocumentDeletionService $deletions): Response
    {
        abort_unless($deletions->delete($id, DeletionReason::Manual), 404, 'The document was not found.');

        return response()->noContent();
    }
}
