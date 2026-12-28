// Every text of the screens must exist in the French catalog: a missing one
// would show in English, silently. Run by the CI, after the front build.
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const catalog = JSON.parse(fs.readFileSync(path.join(root, 'resources/assets/locales/generated/fr-FR.json'), 'utf8'));
const source = path.join(root, 'resources/assets/js');

const missing = new Set();
for (const entry of fs.readdirSync(source, { recursive: true })) {
    if (!/^(product|editor)[\\/].*\.jsx?$/.test(entry)) {
        continue;
    }
    const code = fs.readFileSync(path.join(source, entry), 'utf8');
    for (const match of code.matchAll(/\b__\(\s*(?:'((?:[^'\\]|\\.)*)'|"((?:[^"\\]|\\.)*)")/g)) {
        const raw = match[1] ?? match[2] ?? '';
        const message = raw.replace(/\\(.)/g, '$1');
        if (!catalog[message]) {
            missing.add(message);
        }
    }
}

if (missing.size > 0) {
    console.error(`${missing.size} texte(s) sans traduction française :\n${[...missing].join('\n')}`);
    process.exit(1);
}
console.log('check-product-locale: tout est traduit');
