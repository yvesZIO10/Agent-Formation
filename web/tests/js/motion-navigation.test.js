import fs from 'node:fs';
import path from 'node:path';
import { describe, expect, it } from 'vitest';
import {
    connectionAllowsPrefetch,
    prefetchUrlForLink,
} from '../../resources/assets/js/base/navigation.js';

const root = process.cwd();

function link(href, attributes = {}) {
    const values = new Map(Object.entries({ href, 'data-prefetch': '', ...attributes }));
    return {
        dataset: attributes.dataset || {},
        hasAttribute: (name) => values.has(name),
        getAttribute: (name) => values.get(name) ?? null,
    };
}

function sourceFiles(directory) {
    return fs.readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const target = path.join(directory, entry.name);
        return entry.isDirectory() ? sourceFiles(target) : [target];
    });
}

describe('motion and navigation performance', () => {
    it('prefetches only marked, safe, same-origin GET destinations', () => {
        const base = 'https://app.example.test/app/work-folders/123';

        expect(prefetchUrlForLink(link('/app/chat'), base)).toBe('https://app.example.test/app/chat');
        expect(prefetchUrlForLink(link('https://other.example/app'), base)).toBeNull();
        expect(prefetchUrlForLink(link('/logout'), base)).toBeNull();
        expect(prefetchUrlForLink(link('/app/export'), base)).toBeNull();
        expect(prefetchUrlForLink(link('/download/report', { download: '' }), base)).toBeNull();
        expect(prefetchUrlForLink(link('/app/chat', { target: '_blank' }), base)).toBeNull();
        expect(prefetchUrlForLink(link('/app/chat', { dataset: { method: 'POST' } }), base)).toBeNull();
        expect(prefetchUrlForLink(link('/app/chat', { 'data-no-prefetch': '' }), base)).toBeNull();
        expect(prefetchUrlForLink({
            ...link('/app/chat'),
            hasAttribute: () => false,
        }, base)).toBeNull();
    });

    it('honours data saver and slow network preferences', () => {
        expect(connectionAllowsPrefetch(null)).toBe(true);
        expect(connectionAllowsPrefetch({ saveData: true, effectiveType: '4g' })).toBe(false);
        expect(connectionAllowsPrefetch({ saveData: false, effectiveType: 'slow-2g' })).toBe(false);
        expect(connectionAllowsPrefetch({ saveData: false, effectiveType: '4g' })).toBe(true);
    });

    // Motion itself is Version 5's (transition-all, its durations). What stays
    // is the reduced-motion preference; navigation is classic, as in V5.
    it('honours reduced motion and navigates without view transitions', () => {
        const utilities = fs.readFileSync(path.join(root, 'resources/assets/css/utilities.css'), 'utf8');
        expect(utilities).toContain('prefers-reduced-motion: reduce');
        expect(utilities).not.toContain('@view-transition');
    });

    it('shows a stable Work Folder shell and keeps bfcache eligible', () => {
        const template = fs.readFileSync(path.join(root, 'resources/views/templates/app/work-folder.twig'), 'utf8');
        // The folder is a V5 tool page: its component is the page's (loaded
        // before Alpine starts, like chat or imagine), and the rows' skeleton
        // stands until the overview lands.
        expect(template).toContain('{% set xdata %}workFolderDetail(');
        expect(template).toMatch(/data-work-folder-skeleton x-show="loading\.tasks && loading\.items"/);
        expect(template).toMatch(/data-work-folder-content x-show="!\(loading\.tasks && loading\.items\)" x-cloak/);

        const scripts = sourceFiles(path.join(root, 'resources/assets/js'))
            .filter((file) => /\.(?:js|jsx)$/.test(file))
            .map((file) => fs.readFileSync(file, 'utf8'))
            .join('\n');
        expect(scripts).not.toContain("addEventListener('beforeunload'");
        expect(scripts).toContain("addEventListener('pageshow'");
        expect(scripts).toContain("addEventListener('avatawork:bfcache-restored'");
    });
});
