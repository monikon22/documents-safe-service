<?php

namespace App\Models;

use App\Enums\DeletionReason;
use App\Enums\DocumentType;
use App\Support\Timestamp;
use Carbon\CarbonInterface;
use Database\Factories\DocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property string $id
 * @property string $original_name
 * @property string $storage_path
 * @property DocumentType $extension
 * @property string $mime_type
 * @property int $size_bytes
 * @property CarbonInterface $uploaded_at
 * @property CarbonInterface $expires_at
 * @property CarbonInterface|null $deleted_at
 * @property DeletionReason|null $deletion_reason
 * @property CarbonInterface|null $purged_at
 */
#[Fillable([
    'id', 'original_name', 'storage_path', 'extension', 'mime_type', 'size_bytes',
    'uploaded_at', 'expires_at',
])]
class Document extends Model
{
    /** @use HasFactory<DocumentFactory> */
    use HasFactory, HasUlids;

    /** Keep the microseconds of the timestamp(6) columns. */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'extension' => DocumentType::class,
            'size_bytes' => 'integer',
            'uploaded_at' => 'datetime',
            'expires_at' => 'datetime',
            'deleted_at' => 'datetime',
            'deletion_reason' => DeletionReason::class,
            'purged_at' => 'datetime',
        ];
    }

    /**
     * Available documents: not claimed for deletion and not past their
     * expiry. Every read and delete path goes through this scope, so an
     * expired document disappears at once, before the cleanup command ran.
     *
     * @param  Builder<Document>  $query
     */
    public function scopeActive(Builder $query, ?CarbonInterface $now = null): void
    {
        $query->whereNull('deleted_at')
            ->where('expires_at', '>', Timestamp::db($now ?? now()));
    }

    /**
     * Not yet claimed, but past the expiry: what the cleanup command picks up.
     *
     * @param  Builder<Document>  $query
     */
    public function scopeExpired(Builder $query, ?CarbonInterface $now = null): void
    {
        $query->whereNull('deleted_at')
            ->where('expires_at', '<=', Timestamp::db($now ?? now()));
    }

    /**
     * Claimed for deletion, file not confirmed gone yet.
     *
     * @param  Builder<Document>  $query
     */
    public function scopeAwaitingPurge(Builder $query): void
    {
        $query->whereNotNull('deleted_at')->whereNull('purged_at');
    }

    /**
     * @return HasOne<DocumentDeletionEvent, $this>
     */
    public function deletionEvent(): HasOne
    {
        return $this->hasOne(DocumentDeletionEvent::class);
    }
}
