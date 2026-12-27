const RULE = /^\s*(-{3,}|\*{3,}|_{3,})\s*$/;

/**
 * The slides of a document: a new one after each `---` line, and at each
 * level-1 heading that does not open the page. Code blocks are left whole.
 */
export function splitSlides(content) {
    const lines = String(content || '').replace(/\r\n/g, '\n').split('\n');
    const slides = [[]];
    let fence = null;
    lines.forEach((line, i) => {
        const opens = line.match(/^\s*(```|~~~)/);
        if (opens) {
            fence = fence ? (line.trim().startsWith(fence) ? null : fence) : opens[1];
        } else if (!fence) {
            if (RULE.test(line) && (i === 0 || lines[i - 1].trim() === '')) {
                slides.push([]);
                return;
            }
            if (/^# /.test(line) && slides[slides.length - 1].some((l) => l.trim())) {
                slides.push([]);
            }
        }
        slides[slides.length - 1].push(line);
    });
    const out = slides.map((s) => s.join('\n').trim()).filter(Boolean);
    return out.length ? out : [''];
}

/** The document again: one `---` between two slides. */
export function joinSlides(slides) {
    return `${slides.map((s) => s.trim()).join('\n\n---\n\n')}\n`;
}
