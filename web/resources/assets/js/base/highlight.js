'use strict';

import hljs from 'highlight.js/lib/core';
import plaintext from 'highlight.js/lib/languages/plaintext';
import bash from 'highlight.js/lib/languages/bash';
import css from 'highlight.js/lib/languages/css';
import diff from 'highlight.js/lib/languages/diff';
import xml from 'highlight.js/lib/languages/xml';
import javascript from 'highlight.js/lib/languages/javascript';
import json from 'highlight.js/lib/languages/json';
import markdown from 'highlight.js/lib/languages/markdown';
import php from 'highlight.js/lib/languages/php';
import python from 'highlight.js/lib/languages/python';
import sql from 'highlight.js/lib/languages/sql';
import typescript from 'highlight.js/lib/languages/typescript';
import yaml from 'highlight.js/lib/languages/yaml';

const commonLanguages = {
    plaintext,
    bash,
    css,
    diff,
    xml,
    javascript,
    json,
    markdown,
    php,
    python,
    sql,
    typescript,
    yaml,
};

for (const [name, language] of Object.entries(commonLanguages)) {
    hljs.registerLanguage(name, language);
}

const aliases = {
    c: 'c',
    cpp: 'cpp',
    cs: 'csharp',
    csharp: 'csharp',
    go: 'go',
    html: 'xml',
    java: 'java',
    js: 'javascript',
    jsx: 'javascript',
    kotlin: 'kotlin',
    py: 'python',
    rb: 'ruby',
    ruby: 'ruby',
    rust: 'rust',
    shell: 'bash',
    sh: 'bash',
    swift: 'swift',
    text: 'plaintext',
    ts: 'typescript',
    tsx: 'typescript',
    yml: 'yaml',
};

const optionalLoaders = {
    c: () => import('highlight.js/lib/languages/c'),
    cpp: () => import('highlight.js/lib/languages/cpp'),
    csharp: () => import('highlight.js/lib/languages/csharp'),
    go: () => import('highlight.js/lib/languages/go'),
    java: () => import('highlight.js/lib/languages/java'),
    kotlin: () => import('highlight.js/lib/languages/kotlin'),
    ruby: () => import('highlight.js/lib/languages/ruby'),
    rust: () => import('highlight.js/lib/languages/rust'),
    swift: () => import('highlight.js/lib/languages/swift'),
};
const pending = new Map();

export function normalizeHighlightLanguage(language) {
    const name = String(language || 'plaintext').trim().toLowerCase();
    return aliases[name] || name || 'plaintext';
}

export function getHighlighter() {
    return hljs;
}

export async function loadHighlightLanguage(language) {
    const name = normalizeHighlightLanguage(language);
    if (hljs.getLanguage(name) || !optionalLoaders[name]) {
        return name;
    }

    if (!pending.has(name)) {
        pending.set(name, optionalLoaders[name]().then((module) => {
            hljs.registerLanguage(name, module.default);
            return name;
        }));
    }

    return pending.get(name);
}

export async function highlightCode(code, language) {
    const name = await loadHighlightLanguage(language);
    const supported = hljs.getLanguage(name) ? name : 'plaintext';
    return hljs.highlight(String(code || ''), { language: supported }).value;
}

hljs.configure({ ignoreUnescapedHTML: true });
hljs.safeMode();
