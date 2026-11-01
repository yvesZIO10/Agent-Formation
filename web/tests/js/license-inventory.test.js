import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { classify, collect, render } from '../../scripts/license-inventory.mjs';

const composerLock = {
    packages: [
        { name: 'vendor/permissive', version: '1.0.0', license: ['MIT'] },
        { name: 'nette/utils', version: 'v4.1.5', license: ['BSD-3-Clause', 'GPL-2.0-only', 'GPL-3.0-only'] },
        { name: 'vendor/copyleft', version: '2.0.0', license: ['GPL-3.0-only'] },
        { name: 'vendor/silent', version: '0.1.0' },
    ],
    'packages-dev': [{ name: 'vendor/tool', version: '3.0.0', license: ['BSD-3-Clause'] }],
};
const npmLock = {
    packages: {
        '': { name: 'root' },
        'node_modules/left-pad': { version: '1.3.0', license: 'MIT' },
        'node_modules/@scope/agpl': { version: '1.0.0', license: 'AGPL-3.0-only', dev: true },
        'node_modules/a/node_modules/lightningcss': { version: '1.32.0', license: 'MPL-2.0', dev: true },
    },
};

describe('licence inventory', () => {
    const packages = collect(composerLock, npmLock);
    const find = name => packages.find(entry => entry.name === name);

    it('lists every locked package with its scope', () => {
        expect(packages).toHaveLength(8);
        expect(find('vendor/tool').scope).toBe('development');
        expect(find('left-pad')).toMatchObject({ ecosystem: 'npm', scope: 'production', licenses: ['MIT'] });
        expect(find('lightningcss').version).toBe('1.32.0');
        expect(find('@scope/agpl').scope).toBe('development');
    });

    it('accepts a simple permissive licence without review', () => {
        expect(classify(find('vendor/permissive')).status).toBe('permissive');
        expect(classify(find('vendor/tool')).status).toBe('permissive');
    });

    it('keeps a reviewed multi-licensed package with its decision', () => {
        const verdict = classify(find('nette/utils'));

        expect(verdict.status).toBe('reviewed');
        expect(verdict.note).toContain('BSD-3-Clause retenue');
    });

    it('refuses copyleft, unknown and missing licences until they are reviewed', () => {
        expect(classify(find('vendor/copyleft')).status).toBe('unreviewed');
        expect(classify(find('@scope/agpl')).status).toBe('unreviewed');
        expect(classify(find('vendor/silent'))).toEqual({ status: 'unreviewed', note: 'aucune licence déclarée' });
    });

    it('treats a permissive licence offered with a copyleft one as a choice to review', () => {
        const entry = { ecosystem: 'composer', name: 'vendor/dual', licenses: ['MIT', 'GPL-2.0-only'] };

        expect(classify(entry)).toEqual({ status: 'unreviewed', note: 'multi-licence non examinée' });
    });

    it('flags what needs attention in the rendered inventory', () => {
        const rendered = render(packages);

        expect(rendered).toContain('| vendor/copyleft | 2.0.0 | composer | production | GPL-3.0-only | **NON EXAMINÉ** : licence non examinée |');
        expect(rendered).toContain('| nette/utils | v4.1.5 | composer | production | BSD-3-Clause ou GPL-2.0-only ou GPL-3.0-only |');
        expect(rendered).not.toMatch(/\| vendor\/permissive \|[^\n]*Examen/);
        expect(render(packages)).toBe(rendered);
    });

    it('matches the inventory committed for the current lock files', () => {
        const current = render(collect(
            JSON.parse(readFileSync('composer.lock', 'utf8')),
            JSON.parse(readFileSync('package-lock.json', 'utf8')),
        ));

        expect(readFileSync('docs/legal/OPEN_SOURCE_INVENTORY.md', 'utf8')).toBe(current);
        expect(current).not.toContain('NON EXAMINÉ');
    });
});
