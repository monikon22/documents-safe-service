<?php

namespace App\Rules;

use App\Enums\DocumentType;
use App\Services\Documents\Validation\DocumentInspector;
use App\Services\Documents\Validation\InvalidDocumentException;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * Validates what the file really contains and that its name agrees with it.
 * After a successful run the detected type is available through type().
 */
class DocumentContent implements ValidationRule
{
    private ?DocumentType $type = null;

    public function __construct(private readonly DocumentInspector $inspector) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile) {
            return;
        }

        try {
            $type = $this->inspector->inspect((string) $value->getRealPath());
        } catch (InvalidDocumentException $e) {
            $fail($e->getMessage());

            return;
        }

        $extension = strtolower($value->getClientOriginalExtension());

        if ($extension !== $type->value) {
            $fail(sprintf('The file name ends in ".%s", but the content is a %s document.', $extension, strtoupper($type->value)));

            return;
        }

        $this->type = $type;
    }

    public function type(): ?DocumentType
    {
        return $this->type;
    }
}
