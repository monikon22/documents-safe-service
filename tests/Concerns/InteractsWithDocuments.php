<?php

namespace Tests\Concerns;

use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\After;
use ZipArchive;

trait InteractsWithDocuments
{
    /** @var list<string> */
    private array $temporaryFiles = [];

    #[After]
    protected function tearDownTemporaryFiles(): void
    {
        foreach ($this->temporaryFiles as $path) {
            @unlink($path);
        }

        $this->temporaryFiles = [];
    }

    protected function fixturePath(string $name): string
    {
        return base_path('tests/Fixtures/files/'.$name);
    }

    /**
     * An upload backed by a fixture. The client name and MIME type are free
     * to lie, exactly like a real request.
     */
    protected function fixtureUpload(string $fixture, ?string $clientName = null, string $clientMime = 'application/octet-stream'): UploadedFile
    {
        return new UploadedFile($this->fixturePath($fixture), $clientName ?? $fixture, $clientMime, null, true);
    }

    protected function contentUpload(string $content, string $clientName, string $clientMime = 'application/octet-stream'): UploadedFile
    {
        $path = $this->temporaryFile($content);

        return new UploadedFile($path, $clientName, $clientMime, null, true);
    }

    protected function temporaryFile(string $content = ''): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ds-test');
        file_put_contents($path, $content);

        return $this->temporaryFiles[] = $path;
    }

    /**
     * A structurally valid PDF of exactly $bytes bytes (padding sits in the
     * middle, so the %%EOF trailer stays at the end).
     */
    protected function pdfOfSize(int $bytes): string
    {
        $head = "%PDF-1.4\n%";
        $tail = "\n%%EOF\n";

        return $head.str_repeat('x', $bytes - strlen($head) - strlen($tail)).$tail;
    }

    /**
     * A zip with the given entries (name => content), stored in a temporary file.
     *
     * @param  array<string, string>  $entries
     */
    protected function zipFile(array $entries, ?string $encryptWithPassword = null): string
    {
        $path = $this->temporaryFile();
        unlink($path);

        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL);

        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);

            if ($encryptWithPassword !== null) {
                $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $encryptWithPassword);
            }
        }

        $zip->close();

        return $path;
    }

    /**
     * Entries of a minimal valid DOCX, to be extended or overridden.
     *
     * @param  array<string, string>  $merge
     * @return array<string, string>
     */
    protected function docxEntries(array $merge = []): array
    {
        return $merge + [
            '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"></Types>',
            '_rels/.rels' => '<?xml version="1.0"?><Relationships/>',
            'word/document.xml' => '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>',
        ];
    }
}
