<?php

namespace App\Http\Resources;

use App\Models\Document;
use App\Support\Timestamp;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Number;

/**
 * @mixin Document
 */
class DocumentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'original_name' => $this->original_name,
            'extension' => $this->extension->value,
            'mime_type' => $this->mime_type,
            'size_bytes' => $this->size_bytes,
            'size_human' => Number::fileSize($this->size_bytes, 0, 1),
            'uploaded_at' => Timestamp::iso($this->uploaded_at),
            'expires_at' => Timestamp::iso($this->expires_at),
            'expires_in_seconds' => max(0, $this->expires_at->getTimestamp() - now()->getTimestamp()),
        ];
    }
}
