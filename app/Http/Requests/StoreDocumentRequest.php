<?php

namespace App\Http\Requests;

use App\Enums\DocumentType;
use App\Rules\DocumentContent;
use App\Services\Documents\Validation\DocumentInspector;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Number;
use LogicException;

class StoreDocumentRequest extends FormRequest
{
    private ?DocumentContent $contentRule = null;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Extension whitelist, exact byte limit, then the content check. The
     * limit is compared in bytes: Laravel's "max" rule counts kilobytes and
     * would blur the boundary.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $maxBytes = (int) config('documents.upload_max_bytes');

        $this->contentRule = new DocumentContent(app(DocumentInspector::class));

        return [
            'file' => [
                'bail',
                'required',
                'file',
                'extensions:pdf,docx',
                function (string $attribute, mixed $value, Closure $fail) use ($maxBytes): void {
                    if ($value instanceof UploadedFile && $value->getSize() > $maxBytes) {
                        $fail('The file is larger than the allowed '.Number::fileSize($maxBytes, 0, 1).'.');
                    }
                },
                $this->contentRule,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'Choose a PDF or DOCX file to upload.',
            'file.file' => 'The upload failed. Try again with a smaller file.',
            'file.extensions' => 'Only PDF and DOCX files are allowed.',
        ];
    }

    /**
     * The type found by content inspection (only after validation passed).
     */
    public function detectedType(): DocumentType
    {
        return $this->contentRule?->type()
            ?? throw new LogicException('The request has not been validated.');
    }
}
