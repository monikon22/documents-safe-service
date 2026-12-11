import { readFile } from 'node:fs/promises';
import path from 'node:path';
import type { APIRequestContext, APIResponse } from '@playwright/test';
import { MIME } from './files';

/** JSON resource of a document (contract 3.6). */
export interface DocumentResource {
    id: string;
    original_name: string;
    extension: string;
    mime_type: string;
    size_bytes: number;
    size_human: string;
    uploaded_at: string;
    expires_at: string;
    expires_in_seconds: number;
}

export interface DocumentList {
    data: DocumentResource[];
    meta: { current_page: number; last_page: number; per_page: number; total: number };
}

export interface UploadOptions {
    /** File name sent to the server (the document's original_name). Default: the basename of the path. */
    name?: string;
    /** Declared content type. Default: derived from the name's extension. */
    mimeType?: string;
}

const CSRF_META = /<meta\s+name="csrf-token"\s+content="([^"]+)"/;

/**
 * The JSON API as the browser uses it: the session cookie and the CSRF token
 * come from a page request, the context keeps the cookie.
 */
export class DocumentsApi {
    private csrfToken: string | undefined;

    constructor(private readonly request: APIRequestContext) {}

    private async csrf(): Promise<string> {
        if (!this.csrfToken) {
            const page = await this.request.get('/');
            if (!page.ok()) {
                throw new Error(`GET / answered ${page.status()}`);
            }
            const match = CSRF_META.exec(await page.text());
            if (!match) {
                throw new Error('the upload page has no csrf-token meta tag');
            }
            this.csrfToken = match[1];
        }
        return this.csrfToken;
    }

    /** Raw response: specs that assert on 422/429 need the status and the body. */
    async uploadRaw(filePath: string, options: UploadOptions = {}): Promise<APIResponse> {
        const name = options.name ?? path.basename(filePath);
        const extension = path.extname(name).slice(1).toLowerCase();
        return this.request.post('/api/documents', {
            headers: { 'X-CSRF-TOKEN': await this.csrf(), Accept: 'application/json' },
            multipart: {
                file: {
                    name,
                    mimeType: options.mimeType ?? MIME[extension as keyof typeof MIME] ?? 'application/octet-stream',
                    buffer: await readFile(filePath),
                },
            },
        });
    }

    /** Uploads a file and returns the created document; anything but 201 throws. */
    async upload(filePath: string, options: UploadOptions = {}): Promise<DocumentResource> {
        const response = await this.uploadRaw(filePath, options);
        if (response.status() !== 201) {
            throw new Error(`upload of ${options.name ?? filePath} answered ${response.status()}: ${await response.text()}`);
        }
        return ((await response.json()) as { data: DocumentResource }).data;
    }

    async list(page = 1): Promise<DocumentList> {
        const response = await this.request.get('/api/documents', { params: { page }, headers: { Accept: 'application/json' } });
        if (!response.ok()) {
            throw new Error(`GET /api/documents answered ${response.status()}`);
        }
        return (await response.json()) as DocumentList;
    }

    /** Returns the status: 204 deleted, 404 not active (already deleted or expired). */
    async remove(id: string): Promise<number> {
        const response = await this.request.delete(`/api/documents/${id}`, {
            headers: { 'X-CSRF-TOKEN': await this.csrf(), Accept: 'application/json' },
        });
        return response.status();
    }
}
