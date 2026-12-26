import { test } from 'node:test';
import assert from 'node:assert/strict';
import { drawsFromOutside, isSameOriginUrl, OUTSIDE_IMAGE, ownPicture, safeRedirect } from './safe-urls.js';

const ORIGIN = 'https://demobox.example';

test('after sign-in, only a path of this site', () => {
    assert.equal(safeRedirect('/app/courses?x=1#h', ORIGIN), '/app/courses?x=1#h');
    for (const evil of ['//evil.example', '/\t/evil.example', '/\n/evil.example', '/\\evil.example', 'https://evil.example', 'javascript:alert(1)', null]) {
        assert.equal(safeRedirect(evil, ORIGIN), null, JSON.stringify(evil));
    }
});

test('an image of the assistant comes from this site only', () => {
    assert.ok(isSameOriginUrl('/api/workspaces/w/media/m/assets/a.png', ORIGIN));
    assert.ok(isSameOriginUrl(`${ORIGIN}/a.png`, ORIGIN));
    for (const evil of ['https://evil.example/x.png?d=secret', '//evil.example/x.png', 'data:image/png;base64,AA==']) {
        assert.equal(isSameOriginUrl(evil, ORIGIN), false, evil);
    }
});

test('a drawing shows its own pictures and calls no other site', () => {
    for (const own of ['/api/workspaces/w/media/m/assets/a.png', `${ORIGIN}/a.png`, 'data:image/png;base64,AA==']) {
        assert.equal(ownPicture(own, ORIGIN), own);
    }
    for (const evil of ['https://evil.example/x.png?d=secret', '//evil.example/x.png', '/\\evil.example/x.png', 'data:text/html,x', '', undefined]) {
        assert.ok(!ownPicture(evil, ORIGIN), String(evil));
    }
    for (const quiet of ['flowchart LR\n  A["Reçu\\nvalidé"] --> B{Image ?}', 'flowchart LR\n  A[https://demobox.example]\n  click A href "https://demobox.example"', 'sequenceDiagram\n  Awa->>Caisse: imprime']) {
        assert.equal(drawsFromOutside(quiet), false, quiet);
    }
    for (const evil of [
        'flowchart LR\n  A@{ img: "https://evil.example/?d=secret", label: "x" }', 'flowchart LR\n  A@{ "img" : "//evil.example" }', 'flowchart LR\n  A@{ "\\x69mg": "https://evil.example" }',
        '%%{init: {"themeCSS": ".node { fill: red }"}}%%\nflowchart LR\n  A', 'flowchart LR\n  style A fill:url(https://evil.example)', 'flowchart LR\n  classDef x fill:u\\72l(https://evil.example)',
    ]) {
        assert.equal(drawsFromOutside(evil), true, evil);
    }
});

test('a document keeps its own images and loses the others', () => {
    const strip = (md) => md.replace(OUTSIDE_IMAGE, '');
    assert.equal(strip('![ok](/api/x.png)'), '![ok](/api/x.png)');
    assert.equal(strip('[a link](https://example.org)'), '[a link](https://example.org)');
    for (const evil of ['![x](https://evil.example/a)', '![x](//evil.example/a)', '![x](/\\evil.example/a)', '![x][r]', '![x][]', '![x]']) {
        assert.equal(strip(evil), '', evil);
    }
});
