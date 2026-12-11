<?php

namespace App\Mail;

use App\Enums\DeletionReason;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * "A document was deleted" notification, built from the event payload v1.
 *
 * Deliberately not ShouldQueue: it is already sent from inside a queue job,
 * queueing it again would hide failures from the job's retry logic.
 */
class DocumentDeletedMail extends Mailable
{
    /**
     * @param  array<string, mixed>  $payload  event payload "document.deleted.v1"
     */
    public function __construct(public readonly array $payload) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Document deleted: '.$this->name());
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.document-deleted',
            text: 'mail.document-deleted-text',
            with: [
                'name' => $this->name(),
                'reason' => $this->reasonText(),
                'uploadedAt' => $this->utc($this->payload['uploaded_at'] ?? null),
                'deletedAt' => $this->utc($this->payload['deleted_at'] ?? null),
                'documentId' => (string) ($this->payload['document_id'] ?? ''),
                'eventId' => (string) ($this->payload['event_id'] ?? ''),
            ],
        );
    }

    /** The name is user input: no line breaks may reach the Subject header. */
    private function name(): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($this->payload['original_name'] ?? '')));
    }

    private function reasonText(): string
    {
        return match (DeletionReason::tryFrom((string) ($this->payload['reason'] ?? ''))) {
            DeletionReason::Manual => 'Deleted manually',
            DeletionReason::Expired => 'Expired: the retention period ended and the document was removed automatically',
            null => 'Unknown reason ('.(string) ($this->payload['reason'] ?? '').')',
        };
    }

    private function utc(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return 'unknown';
        }

        return CarbonImmutable::parse($value)->utc()->format('Y-m-d H:i:s').' UTC';
    }
}
