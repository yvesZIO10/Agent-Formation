// node --test resources/assets/js/product/canvas/document-docx.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { writeFileSync } from 'node:fs';
import { Packer } from 'docx';
import JSZip from 'jszip';
import { documentToDocx } from './document-docx.js';

const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64');
const TEXT = `# Traiter un avoir

## Le contrôle

Un **mot fort**, un *mot penché*, \`un code\` & un [lien](https://demo.test) et un [lien interne](/app/chat).

1. Ouvrir la demande
   - la pièce jointe
2. Contrôler le montant

Puis, une autre liste :

1. Recommencer

- [x] Vu
- [ ] À revoir

> À retenir

| Seuil | Qui |
| --- | --- |
| 5 000 | DAF |

![Écran](/api/capture.png)

![Perdue](/perdue.png)

\`\`\`mermaid
graph LR
A-->B
\`\`\`

\`\`\`js
const a = 1;
const b = 2;
\`\`\`
`;

test('a document becomes a Word file whose headings, lists, tables and links stay editable', async () => {
    const asked = [];
    const { doc, missing } = await documentToDocx(TEXT, 'Traiter un avoir', async (what) => {
        asked.push(Object.keys(what)[0]);
        return what.src === '/perdue.png' ? null : { data: PIXEL, width: 1208, height: 600 };
    }, [['Propriétaire', 'DAF']]);
    assert.equal(missing, 1, 'the picture that cannot be read is counted');
    assert.deepEqual(asked, ['src', 'src', 'mermaid']);

    const buffer = await Packer.toBuffer(doc);
    if (process.env.DOCX_OUT) writeFileSync(process.env.DOCX_OUT, buffer);
    const zip = await JSZip.loadAsync(buffer);
    const xml = await zip.file('word/document.xml').async('string');
    assert.equal(xml.split('>Traiter un avoir</w:t>').length - 1, 1, 'the title already written is not repeated');
    assert.match(xml, /<w:pStyle w:val="Title"\/>/);
    assert.match(xml, /<w:pStyle w:val="Heading2"\/>/);
    assert.match(xml, /<w:b\/>[\s\S]{0,80}mot fort/);
    assert.match(xml, /&amp;/);
    assert.equal(xml.split('<w:hyperlink ').length - 1, 1, 'an address of the app is not a link outside it');
    assert.equal(xml.split('<w:sdt>').length - 1, 2, 'two boxes to check');
    assert.match(xml, /<w:tblHeader\/>/);
    assert.match(xml, /Propriétaire/);
    assert.match(xml, /const b = 2;/);
    assert.equal(xml.split('<w:drawing>').length - 1, 2);
    // Two lists of numbers, two counts: the second one starts again at 1.
    const numbers = [...xml.matchAll(/<w:numId w:val="(\d+)"\/>/g)].map((m) => m[1]);
    assert.equal(numbers.length, 4);
    assert.equal(numbers[0], numbers[2]);
    assert.notEqual(numbers[0], numbers[3]);
    assert.doesNotMatch(xml, /undefined|NaN/);
});
