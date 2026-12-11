import { expect, type APIRequestContext } from '@playwright/test';

export const MAILPIT_URL = (process.env.E2E_MAILPIT_URL ?? 'http://localhost:8025').replace(/\/+$/, '');

interface Address {
    Name: string;
    Address: string;
}

export interface MailSummary {
    ID: string;
    Subject: string;
    Snippet: string;
    Created: string;
    From: Address;
    To: Address[];
}

export interface MailMessage extends MailSummary {
    Text: string;
    HTML: string;
}

/**
 * Mailpit REST API (https://mailpit.axllent.org/docs/api-v1/). Workers share
 * one Mailpit, so tests look messages up by their own unique file name and
 * never wipe the mailbox; deleteAll() is for a single-worker run or a global
 * setup only.
 */
export class MailpitClient {
    constructor(private readonly request: APIRequestContext) {}

    private async json<T>(path: string, params?: Record<string, string>): Promise<T> {
        const response = await this.request.get(`${MAILPIT_URL}${path}`, { params });
        if (!response.ok()) {
            throw new Error(`Mailpit GET ${path} answered ${response.status()}`);
        }
        return (await response.json()) as T;
    }

    async list(): Promise<MailSummary[]> {
        return (await this.json<{ messages: MailSummary[] }>('/api/v1/messages')).messages;
    }

    /** Mailpit search syntax: free text, or subject:"..." / to:... / from:... . */
    async search(query: string): Promise<MailSummary[]> {
        return (await this.json<{ messages: MailSummary[] }>('/api/v1/search', { query })).messages;
    }

    async get(id: string): Promise<MailMessage> {
        return this.json<MailMessage>(`/api/v1/message/${id}`);
    }

    async deleteAll(): Promise<void> {
        const response = await this.request.delete(`${MAILPIT_URL}/api/v1/messages`);
        if (!response.ok()) {
            throw new Error(`Mailpit DELETE /api/v1/messages answered ${response.status()}`);
        }
    }

    /** Deletes the messages that match a search; safe next to parallel workers. */
    async deleteMatching(query: string): Promise<void> {
        const response = await this.request.delete(`${MAILPIT_URL}/api/v1/search`, { params: { query } });
        if (!response.ok()) {
            throw new Error(`Mailpit DELETE /api/v1/search answered ${response.status()}`);
        }
    }

    /**
     * Polls until a message matches the search and returns it with its body.
     * No fixed sleep: expect.poll retries until the deadline.
     */
    async waitForMessage(query: string, timeoutMs = 30_000): Promise<MailMessage> {
        let found: MailSummary | undefined;
        await expect
            .poll(async () => (found = (await this.search(query))[0]), {
                message: `no Mailpit message matches ${query}`,
                timeout: timeoutMs,
                intervals: [250, 500, 1000],
            })
            .toBeDefined();
        return this.get((found as MailSummary).ID);
    }
}
