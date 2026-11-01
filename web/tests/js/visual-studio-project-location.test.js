import { expect, it } from 'vitest';
import { projectLocation } from '../../resources/assets/js/app/visual-studio/project-location.js';
it('replaces the previous project while preserving other URL context', () => {
    expect(projectLocation('http://localhost/app/visual-studio?project=old&folder=abc#canvas', 'new'))
        .toBe('http://localhost/app/visual-studio?project=new&folder=abc#canvas');
});
it('removes a stale project when returning to an unsaved canvas', () => {
    expect(projectLocation('http://localhost/app/visual-studio?project=old', ''))
        .toBe('http://localhost/app/visual-studio');
});
