import { describe, expect, it } from 'vitest';
import {
    mergeRequestHeaders,
    resolveSameOriginApiUrl,
} from '../../resources/assets/js/api-utils.js';

describe('API headers', () => {
    it('adds request headers without losing authentication or workspace context', () => {
        const headers = mergeRequestHeaders({
            'Content-Type': 'application/json',
            Authorization: 'Bearer token',
            'X-Workspace-Id': 'workspace-id',
        }, {
            'Idempotency-Key': 'generation-id',
        });

        expect(headers).toMatchObject({
            'Content-Type': 'application/json',
            Authorization: 'Bearer token',
            'X-Workspace-Id': 'workspace-id',
            'idempotency-key': 'generation-id',
        });
    });

    it('overrides a default header case-insensitively', () => {
        const headers = mergeRequestHeaders(
            { Accept: 'application/json' },
            { accept: 'text/event-stream' }
        );

        expect(Object.keys(headers).filter(key => key.toLowerCase() === 'accept')).toHaveLength(1);
        expect(headers.accept).toBe('text/event-stream');
    });
});

describe('API origin boundary', () => {
    it('normalizes relative requests onto the application origin', () => {
        const url = resolveSameOriginApiUrl(
            'workspaces/123',
            '/api',
            'https://app.avatawork.test'
        );

        expect(url.href).toBe(
            'https://app.avatawork.test/api/workspaces/123'
        );
    });

    it('rejects an absolute cross-origin target before headers are attached', () => {
        expect(() => resolveSameOriginApiUrl(
            'https://attacker.example/collect',
            '',
            'https://app.avatawork.test'
        )).toThrow('Cross-origin API requests are not allowed.');

        expect(() => resolveSameOriginApiUrl(
            '//attacker.example/collect',
            '/api',
            'https://app.avatawork.test'
        )).toThrow('Cross-origin API requests are not allowed.');
    });
});
