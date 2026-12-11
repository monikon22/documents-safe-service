<?php

namespace Tests\Unit\Mail;

use App\Mail\DocumentDeletedMail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Tests\TestCase;

class DocumentDeletedMailTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function payload(array $override = []): array
    {
        return $override + [
            'schema' => 'document.deleted.v1',
            'event_id' => '01j00000000000000000000evt',
            'document_id' => '01j00000000000000000000doc',
            'original_name' => 'report.pdf',
            'extension' => 'pdf',
            'size_bytes' => 1234,
            'reason' => 'manual',
            'uploaded_at' => '2026-12-11T10:00:00.000000Z',
            'deleted_at' => '2026-12-11T11:30:15.000000Z',
        ];
    }

    public function test_subject_and_body_describe_the_deletion(): void
    {
        $mail = new DocumentDeletedMail($this->payload());

        $mail->assertHasSubject('Document deleted: report.pdf');
        $mail->assertSeeInHtml('report.pdf');
        $mail->assertSeeInHtml('Deleted manually');
        $mail->assertSeeInHtml('2026-12-11 10:00:00 UTC');
        $mail->assertSeeInHtml('2026-12-11 11:30:15 UTC');
        $mail->assertSeeInHtml('01j00000000000000000000doc');
        $mail->assertSeeInHtml('01j00000000000000000000evt');
    }

    public function test_the_expired_reason_has_its_own_wording(): void
    {
        $mail = new DocumentDeletedMail($this->payload(['reason' => 'expired']));

        $mail->assertSeeInHtml('Expired: the retention period ended');
        $mail->assertDontSeeInHtml('Deleted manually');
    }

    public function test_has_a_plain_text_alternative(): void
    {
        $mail = new DocumentDeletedMail($this->payload(['reason' => 'expired']));

        $mail->assertSeeInText('Document deleted: report.pdf');
        $mail->assertSeeInText('Expired: the retention period ended');
        $mail->assertSeeInText('Document ID: 01j00000000000000000000doc');
        $mail->assertSeeInText('Event ID:    01j00000000000000000000evt');
    }

    public function test_timestamps_are_shown_in_utc_whatever_the_offset(): void
    {
        $mail = new DocumentDeletedMail($this->payload(['deleted_at' => '2026-12-11T14:00:00+03:00']));

        $mail->assertSeeInText('2026-12-11 11:00:00 UTC');
    }

    public function test_user_data_is_escaped_in_html_and_left_as_is_in_text(): void
    {
        $mail = new DocumentDeletedMail($this->payload(['original_name' => '<script>alert(1)</script> & co.pdf']));

        $mail->assertDontSeeInHtml('<script>', false);
        $mail->assertSeeInHtml('&lt;script&gt;alert(1)&lt;/script&gt; &amp; co.pdf', false);
        $mail->assertSeeInText('<script>alert(1)</script> & co.pdf');
    }

    public function test_line_breaks_cannot_reach_the_subject(): void
    {
        $mail = new DocumentDeletedMail($this->payload(['original_name' => "a\r\nBcc: evil@example.test\r\n.pdf"]));

        $mail->assertHasSubject('Document deleted: a Bcc: evil@example.test .pdf');
    }

    public function test_an_unknown_reason_is_shown_not_hidden(): void
    {
        $mail = new DocumentDeletedMail($this->payload(['reason' => 'mystery']));

        $mail->assertSeeInHtml('Unknown reason (mystery)');
    }

    public function test_is_not_queued_again(): void
    {
        $this->assertNotInstanceOf(ShouldQueue::class, new DocumentDeletedMail($this->payload()));
    }
}
