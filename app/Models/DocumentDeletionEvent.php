<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Outbox row of a logical deletion. The id is the event id of the payload.
 *
 * @property string $id
 * @property string $document_id
 * @property array<string, mixed> $payload
 * @property int $attempts
 * @property CarbonInterface|null $next_attempt_at
 * @property string|null $last_error
 * @property CarbonInterface|null $published_at
 */
#[Fillable(['id', 'document_id', 'payload'])]
class DocumentDeletionEvent extends Model
{
    use HasUlids;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Document, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
