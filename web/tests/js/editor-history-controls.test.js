import { readFile } from 'node:fs/promises';
import path from 'node:path';

import { beforeAll, describe, expect, it } from 'vitest';

const repositoryRoot = path.resolve(import.meta.dirname, '../..');

describe('document editor history controls', () => {
    let editorTemplate;
    let editorHead;
    let editorScript;

    beforeAll(async () => {
        [editorTemplate, editorHead, editorScript] = await Promise.all([
            readFile(path.join(repositoryRoot, 'resources/views/templates/app/editor.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/views/snippets/head/editor.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/assets/js/app/editor.js'), 'utf8'),
        ]);
    });

    it('renders undo and redo once, in the V5 head bar every layout shares', () => {
        expect(editorTemplate).toContain("buttons: '/snippets/head/editor.twig'");
        expect(editorHead.match(/@click="undo\(\)" :disabled="!canUndo"/g)).toHaveLength(1);
        expect(editorHead.match(/@click="redo\(\)" :disabled="!canRedo"/g)).toHaveLength(1);
        expect(editorHead).toContain('ti-arrow-back-up');
        expect(editorHead).toContain('ti-arrow-forward-up');
    });

    it('routes toolbar actions through the same history step used by keyboard shortcuts', () => {
        expect(editorScript).toContain("undo() {\n            return this.stepEditorHistory('undo');");
        expect(editorScript).toContain("redo() {\n            return this.stepEditorHistory('redo');");
        expect(editorScript).toContain("this.stepEditorHistory(direction);");
    });
});
