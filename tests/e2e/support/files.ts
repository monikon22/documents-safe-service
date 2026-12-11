import { fileURLToPath } from 'node:url';

/** Absolute path of a file in tests/Fixtures/files (the same files the PHP tests use). */
function fixture(name: string): string {
    return fileURLToPath(new URL(`../../Fixtures/files/${name}`, import.meta.url));
}

export const MIME = {
    pdf: 'application/pdf',
    docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    txt: 'text/plain',
} as const;

/** Fixture files by purpose (tests/Fixtures/generate-fixtures.php explains each one). */
export const FIXTURES = {
    pdf: fixture('sample.pdf'),
    docx: fixture('sample.docx'),
    /** A Windows executable with a .pdf name. */
    fakePdf: fixture('fake.pdf'),
    /** A valid DOCX with a .pdf name. */
    docxContentPdf: fixture('docx-content.pdf'),
    /** A truncated zip with a .docx name. */
    corruptedDocx: fixture('corrupted.docx'),
    /** 20 MiB of zeros that deflate to a few kilobytes: rejected by the DOCX inspection limits. */
    bombDocx: fixture('bomb.docx'),
    macroDocx: fixture('macro.docx'),
    /** Readable text, extension not allowed. */
    text: fixture('plain.txt'),
} as const;
