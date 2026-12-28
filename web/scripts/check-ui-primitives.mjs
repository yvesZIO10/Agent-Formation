// Enforces Agent-Formation / Suite Design System UI primitive rules at CI time:
// 1. Scrollbars: no ad-hoc inline [scrollbar-*] or [&::-webkit-scrollbar*] Tailwind overrides in JSX;
//    all scrollable surfaces inherit the root scrollbar primitive in product.css (.chat-scroll, .subtle-scroll, .no-scrollbar, or <ScrollArea>).
// 2. Root scrollbar & Suite Design System integrity in product.css & tokens.css.
// 3. Icons: 100% @tabler/icons-react (stroke 1.5), zero lucide-react imports.
// 4. Tooltips: no native HTML title= popups on non-<iframe> interactive elements (use ui/tooltip.jsx).
// 5. Canonical Button/IconButton sizes & shapes.
// 6. No native browser field, player or fold outside ui/ and media/ (the founder, 15/11).
// 7. Nothing in the flow carries a drop shadow: `--ds-shadow-card-flat`, or a border alone.
// 8. Colours are written with their token: the old short names (`text-label-1`…) are gone.
// 9. No text under 12 px (`[font-size:9px]` is for the letters drawn inside a thumbnail).
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const cssPath = path.join(root, 'resources/assets/css/product.css');
const tokensPath = path.join(root, 'resources/assets/css/design-system/tokens.css');
const jsRoot = path.join(root, 'resources/assets/js');

const errors = [];

// 1. Check root scrollbar & Suite DS rules in product.css and tokens.css.
const css = fs.readFileSync(cssPath, 'utf8') + fs.readFileSync(path.join(root, 'resources/assets/css/shared.css'), 'utf8');
const requiredCss = [
    ['./design-system/tokens.css', 'product.css must import ./design-system/tokens.css'],
    ['svg.tabler-icon', 'product.css must enforce uniform 1.5 stroke-width on Tabler icons'],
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

if (!fs.existsSync(tokensPath)) {
    errors.push('design-system/tokens.css: Suite Design System tokens file is missing');
} else {
    const tokensCss = fs.readFileSync(tokensPath, 'utf8');
    for (const needle of ['--ds-surface-1:', '--ds-brand:', '.ds-header-feather', '.ds-footer-feather', '.ds-fade-right']) {
        if (!tokensCss.includes(needle)) {
            errors.push(`design-system/tokens.css: missing required Suite DS token/utility (${needle})`);
        }
    }
}

// 2. Scan product JSX/JS files for primitive bypasses, lucide-react regressions, and title= popups.
for (const entry of fs.readdirSync(jsRoot, { recursive: true })) {
    if (!/^(product|editor)[\\/].*\.jsx?$/.test(entry)) {
        continue;
    }
    const fullPath = path.join(jsRoot, entry);
    const content = fs.readFileSync(fullPath, 'utf8');
    const lines = content.split(/\r?\n/);
    lines.forEach((line, idx) => {
        if (/\[scrollbar-|\[&::-webkit-scrollbar/.test(line)) {
            errors.push(`${entry}:${idx + 1}: ad-hoc inline scrollbar override detected — use chat-scroll, subtle-scroll, no-scrollbar, or <ScrollArea> instead`);
        }
        if (/from\s+['"]lucide-react['"]/.test(line)) {
            errors.push(`${entry}:${idx + 1}: forbidden lucide-react import — use @tabler/icons-react (stroke={1.5}) or components/ui/Icon instead`);
        }
    });
    const btnRe = /<(Button|IconButton)\b[\s\S]*?>/g;
    let m;
    while ((m = btnRe.exec(content))) {
        const tag = m[0];
        const lineNum = content.slice(0, m.index).split('\n').length;
        if (/className=/.test(tag) && /\b(h-\d|h-\[|min-h-|py-\d|size-\d)/.test(tag)) {
            errors.push(`${entry}:${lineNum}: ad-hoc height/size override on <${m[1]}> — use the canonical size prop (xs, sm, md, default, lg, icon, icon-sm, icon-xs) instead`);
        }
        if (m[1] === 'Button' && /className=/.test(tag) && /\brounded-(?!md\b)\S+/.test(tag)) {
            errors.push(`${entry}:${lineNum}: ad-hoc border-radius override on <Button> — keep the canonical rounded-md (8px) or pill prop`);
        }
    }
    // The shop window (landing, module pages) keeps its own drawn scenes.
    const file = entry.replace(/\\/g, '/').replace(/^product\//, '');
    if (!/^pages\/(welcome|modules)\//.test(file)) {
        const at = (index) => content.slice(0, index).split('\n').length;
        if (!/^(ui|media)\//.test(file)) {
            for (const found of content.matchAll(/type="(checkbox|radio|color|date|datetime-local|month|week|time|range)"|<(select|details|summary|dialog|progress|meter)[\s>]|<(?:video|audio)\b[^>]*\scontrols\b/g)) {
                errors.push(`${file}:${at(found.index)}: native component (${found[0].trim().slice(0, 40)}) — use the primitives of ui/ and media/ (Checkbox, Radio, ColorPicker, DatePicker, TimeInput, Slider, Select, Disclosure, VideoFile, AudioFile)`);
            }
        }
        lines.forEach((line, idx) => {
            const floats = /\b(absolute|fixed|sticky|pointer-events-auto|renderItemMenu)\b/.test(line);
            if (/(?<![\w-])shadow-(xs|sm|md|lg|xl|2xl|float|tile|panel-sm)(?![\w-])|shadow-\[(?!inset|var\(--ds)[^\]]*\]/.test(line)
                || (!floats && /shadow-\[var\(--ds-shadow-(tile|panel-sm)\)\]/.test(line))) {
                errors.push(`${file}:${idx + 1}: drop shadow — in the flow use shadow-[var(--ds-shadow-card-flat)], above the page a --ds-shadow-* token`);
            }
            if (/text-\[(?:[0-9]|1[01])(?:\.\d+)?px\]/.test(line)) {
                errors.push(`${file}:${idx + 1}: text under 12 px`);
            }
        });
    }
    lines.forEach((line, idx) => {
        const old = /(?<=[\s'"`:!(])(?:text|bg|border(?:-[tblrxy])?|ring|divide|fill|stroke|from|via|to|outline|decoration|accent|caret|placeholder)-(?:label-[1-4]|fill-[1-4](?:-hover)?|hairline|stroke|separator|surface(?:-2|-hover)?|ground|bubble|primary(?:-foreground)?|muted(?:-foreground)?|destructive|success|warning|border|input|foreground|background|card|popover)(?=[\s'"`}!/]|$)/.exec(line);
        if (old && !/^\s*(\/\/|\*|\/\*)/.test(line)) {
            errors.push(`${file}:${idx + 1}: old colour name « ${old[0]} » — write the token, e.g. text-[var(--ds-text-primary)]`);
        }
    });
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
console.log('check-ui-primitives: toutes les primitives UI et règles Suite Design System sont conformes');
