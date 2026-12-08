// Enforces Agent-Formation UI primitive rules at CI time so components never drift:
// 1. Scrollbars: no ad-hoc inline [scrollbar-*] or [&::-webkit-scrollbar*] Tailwind overrides in JSX;
//    all scrollable surfaces inherit the root scrollbar primitive in product.css (.chat-scroll, .subtle-scroll, .no-scrollbar, or <ScrollArea>).
// 2. Root scrollbar primitive integrity in product.css: arrowless, floating pill caps, and radius-matched corner insets.
// 3. Tooltips: no native HTML title= popups on non-<iframe> interactive elements (use ui/tooltip.jsx).
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const cssPath = path.join(root, 'resources/assets/css/product.css');
const jsRoot = path.join(root, 'resources/assets/js/product');

const errors = [];

// 1. Check root scrollbar primitive rules in product.css.
const css = fs.readFileSync(cssPath, 'utf8');
const requiredCss = [
    ['*::-webkit-scrollbar-button', 'Root scrollbar primitive must hide browser arrow buttons (*::-webkit-scrollbar-button)'],
    ['background-clip: content-box', 'Root scrollbar thumb must float inside borders via background-clip: content-box'],
    ['border-radius: 9999px', 'Root scrollbar thumb must preserve rounded pill caps (border-radius: 9999px)'],
    ['.rounded-lg::-webkit-scrollbar-track', 'Root scrollbar primitive must inset tracks inside rounded-lg boxes'],
    ['.rounded-xl::-webkit-scrollbar-track', 'Root scrollbar primitive must inset tracks inside rounded-xl boxes'],
    ['.rounded-2xl::-webkit-scrollbar-track', 'Root scrollbar primitive must inset tracks inside rounded-2xl boxes'],
];
for (const [needle, message] of requiredCss) {
    if (!css.includes(needle)) {
        errors.push(`product.css: ${message}`);
    }
}

// 2. Scan product JSX/JS files for scrollbar primitive bypasses and Button/IconButton height drift.
for (const entry of fs.readdirSync(jsRoot, { recursive: true })) {
    if (!/\.jsx?$/.test(entry)) {
        continue;
    }
    const fullPath = path.join(jsRoot, entry);
    const content = fs.readFileSync(fullPath, 'utf8');
    const lines = content.split(/\r?\n/);
    lines.forEach((line, idx) => {
        if (/\[scrollbar-|\[&::-webkit-scrollbar/.test(line)) {
            errors.push(`${entry}:${idx + 1}: ad-hoc inline scrollbar override detected — use chat-scroll, subtle-scroll, no-scrollbar, or <ScrollArea> instead`);
        }
    });
    const btnRe = /<(Button|IconButton)\b[\s\S]*?>/g;
    let m;
    while ((m = btnRe.exec(content))) {
        const tag = m[0];
        const lineNum = content.slice(0, m.index).split('\n').length;
        if (/className=/.test(tag) && /\b(h-\d|h-\[|min-h-|py-\d|size-\d)/.test(tag)) {
            errors.push(`${entry}:${lineNum}: ad-hoc height/size override on <${m[1]}> — use the canonical size prop (xs, sm, default, lg, icon, icon-sm, icon-xs) instead`);
        }
        if (m[1] === 'Button' && /className=/.test(tag) && /\brounded-(?!md\b)\S+/.test(tag)) {
            errors.push(`${entry}:${lineNum}: ad-hoc border-radius override on <Button> — keep the canonical rounded-md (8px) button primitive shape`);
        }
    }
    const htmlTitleRe = /<(button|a|span|div|p|li|h[1-6])\b[^>]*?\btitle=/g;
    while ((m = htmlTitleRe.exec(content))) {
        const lineNum = content.slice(0, m.index).split('\n').length;
        errors.push(`${entry}:${lineNum}: native HTML title= attribute on <${m[1]}> — use <Tooltip> (ui/tooltip.jsx) or aria-label instead`);
    }
}

if (errors.length > 0) {
    console.error(`check-ui-primitives: ${errors.length} écart(s) détecté(s) :\n${errors.join('\n')}`);
    process.exit(1);
}
console.log('check-ui-primitives: toutes les primitives UI sont conformes');
