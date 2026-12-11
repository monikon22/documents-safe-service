import { randomBytes } from 'node:crypto';
import path from 'node:path';
import { test as base } from '@playwright/test';
import { DocumentsApi, type DocumentResource, type UploadOptions } from './api';
import { MailpitClient } from './mailpit';
import { TestingApi } from './testing';

export { expect } from '@playwright/test';
export { FIXTURES, MIME } from './files';

export interface OwnDocuments extends DocumentsApi {
    /** A file name no other worker or run uses: <stem>-w<worker>-<random>.<ext>. */
    uniqueName(fileName: string): string;
    /** Uploads under a unique name (unless options.name is given); the document is deleted after the test. */
    uploadOwn(filePath: string, options?: UploadOptions): Promise<DocumentResource>;
    /** Marks a document uploaded some other way (the browser) for deletion after the test. */
    track(id: string): void;
}

interface Fixtures {
    /** The JSON API plus per-test unique names and cleanup of the documents the test created. */
    documents: OwnDocuments;
    testing: TestingApi;
    mailpit: MailpitClient;
}

/**
 * The `test` every spec imports. Each test gets unique file names, so parallel
 * workers and repeated runs never see each other's documents, and the
 * documents it created are deleted afterwards (404 is fine: the test may have
 * deleted or expired them itself).
 */
export const test = base.extend<Fixtures>({
    documents: async ({ request }, use, testInfo) => {
        const api = new DocumentsApi(request);
        const created: string[] = [];
        const uniqueName = (fileName: string): string => {
            const { name, ext } = path.parse(fileName);
            return `${name}-w${testInfo.workerIndex}-${randomBytes(4).toString('hex')}${ext}`;
        };
        const own = Object.assign(api, {
            uniqueName,
            async uploadOwn(filePath: string, options: UploadOptions = {}): Promise<DocumentResource> {
                const document = await api.upload(filePath, { ...options, name: options.name ?? uniqueName(path.basename(filePath)) });
                created.push(document.id);
                return document;
            },
            track(id: string): void {
                created.push(id);
            },
        });
        await use(own);
        for (const id of created) {
            await api.remove(id);
        }
    },
    testing: async ({ request }, use) => {
        await use(new TestingApi(request));
    },
    mailpit: async ({ request }, use) => {
        await use(new MailpitClient(request));
    },
});
