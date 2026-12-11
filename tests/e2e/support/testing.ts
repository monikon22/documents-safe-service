import type { APIRequestContext } from '@playwright/test';

export interface CleanupResult {
    [counter: string]: unknown;
}

/**
 * The staging-only /_testing endpoints (TESTING_ENDPOINTS_ENABLED=true). They
 * sit outside the web middleware group: no session, no CSRF token.
 */
export class TestingApi {
    constructor(private readonly request: APIRequestContext) {}

    /** Moves the expiry of an active document into the past; it disappears from the API at once. */
    async expire(id: string): Promise<void> {
        const response = await this.request.post(`/_testing/documents/${id}/expire`);
        if (!response.ok()) {
            throw new Error(`expiring ${id} answered ${response.status()}`);
        }
    }

    /** Runs documents:cleanup synchronously: expired documents are deleted and notifications queued. */
    async cleanup(): Promise<CleanupResult> {
        const response = await this.request.post('/_testing/cleanup');
        if (!response.ok()) {
            throw new Error(`cleanup answered ${response.status()}`);
        }
        return ((await response.json()) as { data: CleanupResult }).data;
    }
}
