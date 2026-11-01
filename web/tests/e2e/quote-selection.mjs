import { chromium } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const module = fs.readFileSync(
    path.join(root, 'resources/assets/js/base/selection.js'),
    'utf8'
);

/**
 * Real browser, real CSS, real Range.
 *
 * The defect this covers cannot be reproduced without a layout engine:
 * `Range.toString()` returns DOM text and ignores CSS, so a hover card hidden
 * with `visibility` was quoted along with the sentence. Node's test harness has
 * no DOM at all, so this runs the module in Chromium.
 */
const PAGE = `
<style>
  .watch-cite { position: relative; display: inline-block; }
  .watch-cite-card { position: absolute; opacity: 0; visibility: hidden; }
  .gone { display: none; }
</style>
<div id="content">
  <p id="p1">La Chine prévoit le déploiement de 10 000 robots pour automatiser sa production<span class="watch-cite"><a class="watch-cite-chip"><i aria-hidden="true"></i><span>instagram</span><span>+1</span></a><span class="watch-cite-card"><span>instagram</span><span>Dormir Au Courant on Instagram: "1.000 robots seront livrés"</span></span></span>.</p>
  <p id="p2">Des avancées technologiques majeures portent ces robots.</p>
  <p id="p3">Visible <span class="gone">JAMAIS</span> suite.</p>
</div>
`;

const cases = [
    {
        name: 'a sentence carrying a citation chip',
        run: (win) => {
            const p = win.document.getElementById('p1');
            const range = win.document.createRange();
            range.selectNodeContents(p);
            return range;
        },
        expected:
            'La Chine prévoit le déploiement de 10 000 robots pour automatiser sa production.',
    },
    {
        name: 'a selection spanning two paragraphs',
        run: (win) => {
            const range = win.document.createRange();
            range.setStart(win.document.getElementById('p1').firstChild, 0);
            const p2 = win.document.getElementById('p2');
            range.setEnd(p2.firstChild, p2.firstChild.data.length);
            return range;
        },
        expected:
            'La Chine prévoit le déploiement de 10 000 robots pour automatiser sa production.\n'
            + 'Des avancées technologiques majeures portent ces robots.',
    },
    {
        name: 'a display:none element inside the selection',
        run: (win) => {
            const range = win.document.createRange();
            range.selectNodeContents(win.document.getElementById('p3'));
            return range;
        },
        expected: 'Visible suite.',
    },
    {
        name: 'a partial selection inside one text node',
        run: (win) => {
            const node = win.document.getElementById('p2').firstChild;
            const range = win.document.createRange();
            range.setStart(node, 4);
            range.setEnd(node, 13);
            return range;
        },
        expected: 'avancées',
    },
];

const browser = await chromium.launch();
const page = await browser.newPage();
await page.setContent(PAGE);
// The module is an ES module; load it as one and hang its export on window.
await page.evaluate((source) => {
    const blob = new Blob([source], { type: 'text/javascript' });
    return import(URL.createObjectURL(blob)).then((m) => {
        window.selectionText = m.selectionText;
    });
}, module);

let failed = 0;

for (const testCase of cases) {
    const actual = await page.evaluate(
        ({ body }) => {
            const range = new Function('win', `return (${body})(win)`)(window);
            return window.selectionText(range);
        },
        { body: testCase.run.toString() }
    );

    const ok = actual === testCase.expected;

    if (!ok) {
        failed++;
    }

    console.log(`  [${ok ? 'OK  ' : 'ECHEC'}] ${testCase.name}`);

    if (!ok) {
        console.log(`      attendu : ${JSON.stringify(testCase.expected)}`);
        console.log(`      obtenu  : ${JSON.stringify(actual)}`);
    }
}

// The behaviour that started this, stated as a contract.
const naive = await page.evaluate(() => {
    const range = document.createRange();
    range.selectNodeContents(document.getElementById('p1'));
    return range.toString();
});

console.log(
    `\n  [${naive.includes('Dormir Au Courant') ? 'OK  ' : '?   '}] `
    + 'range.toString() does carry the hidden card — the defect is real'
);

await browser.close();

console.log(`\n${failed === 0 ? '[OK  ]' : '[ECHEC]'} ${cases.length - failed}/${cases.length}`);
process.exit(failed === 0 ? 0 : 1);
