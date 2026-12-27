/**
 * A document of the canvas as a Word file (.docx) that stays editable: real headings, lists, tables, links and check
 * boxes. Only the pictures and the diagrams are images.
 */
import {
    AlignmentType, BorderStyle, CheckBox, Document, ExternalHyperlink, Footer, HeadingLevel, ImageRun, LevelFormat, Packer,
    PageNumber, Paragraph, ShadingType, Table, TableCell, TableRow, TextRun, WidthType,
} from 'docx';
import { renderVisualSvgString } from '../visuals/visual-svg.js';
import { parseVisualJson } from '../visuals/visual-spec.js';
import { markdown } from './extensions.js';

// An A4 page with margins of 2.5 cm: its text is 9 070 twentieths of a point wide, 604 px.
const PAGE = { width: 11906, height: 16838 };
const MARGIN = 1418;
const TEXT_WIDTH = PAGE.width - 2 * MARGIN;
const TEXT_PX = Math.floor(TEXT_WIDTH / 15);
const MAX_PX = 820;
const STEP = 425; // the indent of one level of a list
const LINE = 'D4D4D8';
const MUTED = '71717A';

const HEADINGS = [HeadingLevel.HEADING_1, HeadingLevel.HEADING_2, HeadingLevel.HEADING_3];
const ALIGN = { center: AlignmentType.CENTER, right: AlignmentType.RIGHT, justify: AlignmentType.JUSTIFIED };
const border = (color = LINE, size = 4) => ({ style: BorderStyle.SINGLE, size, color, space: 6 });
const plain = (node) => (node.text || '') + (node.content || []).map(plain).join('');

/**
 * `picture({ src } | { svg } | { mermaid })` gives `{ data, width, height }` (a PNG), or null when it cannot be read: the
 * browser draws it (`exportDocx`), the tests answer for it.
 *
 * @returns {Promise<{ doc: Document, missing: number }>}
 */
export async function documentToDocx(content, title, picture, details = []) {
    const source = markdown().parse(content);
    const lang = globalThis.document?.documentElement.lang || 'fr-FR';
    const starts = new Set();
    let lists = 0;
    let missing = 0;

    const image = async (what, alt, width = TEXT_PX) => {
        const drawn = await picture(what);
        if (!drawn) {
            missing += 1;
            return null;
        }
        const scale = Math.min(1, width / drawn.width, MAX_PX / drawn.height);
        const text = alt || title || 'Image';
        return new ImageRun({
            type: 'png',
            data: drawn.data,
            transformation: { width: Math.round(drawn.width * scale), height: Math.round(drawn.height * scale) },
            altText: { name: text, title: text, description: text },
        });
    };

    const inline = async (nodes = [], width) => {
        const out = [];
        for (const node of nodes) {
            if (node.type === 'hardBreak') out.push(new TextRun({ break: 1 }));
            else if (node.type === 'image') out.push(await image({ src: node.attrs?.src || '' }, node.attrs?.alt, width));
            else if (node.type === 'text') {
                const on = Object.fromEntries((node.marks || []).map((mark) => [mark.type, mark.attrs || {}]));
                const href = /^(https?:|mailto:|tel:)/i.test(on.link?.href || '') ? on.link.href : null;
                const run = new TextRun({
                    text: node.text,
                    ...(on.bold ? { bold: true } : {}),
                    ...(on.italic ? { italics: true } : {}),
                    ...(on.strike ? { strike: true } : {}),
                    ...(on.underline ? { underline: {} } : {}),
                    ...(on.code ? { font: 'Consolas', shading: { type: ShadingType.CLEAR, fill: 'F4F4F5' } } : {}),
                    ...(on.highlight ? { highlight: 'yellow' } : {}),
                    ...(href ? { style: 'Hyperlink' } : {}),
                });
                out.push(href ? new ExternalHyperlink({ link: href, children: [run] }) : run);
            } else out.push(...await inline(node.content, width));
        }
        return out.filter(Boolean);
    };

    /** `at`: `{ indent, quote, width, bold }`, what surrounds the block. */
    const blocks = async (nodes = [], at) => {
        const out = [];
        const around = {
            ...(at.indent ? { indent: { left: at.indent } } : {}),
            ...(at.quote ? { border: { left: { ...border('A1A1AA', 12), space: 10 } } } : {}),
        };
        for (const node of nodes) {
            const { type, attrs = {} } = node;
            if (type === 'heading') {
                out.push(new Paragraph({ ...around, heading: HEADINGS[Math.min(3, attrs.level || 1) - 1], children: await inline(node.content, at.width) }));
            } else if (type === 'image') {
                const drawn = await image({ src: attrs.src || '' }, attrs.alt, at.width);
                if (drawn) out.push(new Paragraph({ ...around, children: [drawn] }));
            } else if (type === 'horizontalRule') {
                out.push(new Paragraph({ border: { bottom: border() } }));
            } else if (type === 'blockquote') {
                out.push(...await blocks(node.content, { ...at, quote: true, indent: at.indent + 280, width: at.width - 19 }));
            } else if (type === 'codeBlock') {
                const code = plain(node);
                const language = String(attrs.language || '').toLowerCase();
                const spec = language === 'visual' ? parseVisualJson(code) : null;
                const drawn = spec || language === 'mermaid'
                    ? await image(spec ? { svg: renderVisualSvgString(spec, { trimEmptyBottom: true }) } : { mermaid: code }, spec?.title, at.width)
                    : null;
                if (drawn) out.push(new Paragraph({ ...around, alignment: AlignmentType.CENTER, children: [drawn] }));
                else if (!spec) {
                    out.push(new Paragraph({
                        ...around,
                        shading: { type: ShadingType.CLEAR, fill: 'F4F4F5' },
                        children: code.split('\n').map((text, i) => new TextRun({ text, font: 'Consolas', size: 18, ...(i ? { break: 1 } : {}) })),
                    }));
                }
            } else if (type === 'bulletList' || type === 'orderedList' || type === 'taskList') {
                out.push(...await list(node, at));
            } else if (type === 'table') {
                out.push(await table(node, at), new Paragraph({ spacing: { after: 60 } }));
            } else {
                out.push(new Paragraph({
                    ...around,
                    ...(ALIGN[attrs.textAlign] ? { alignment: ALIGN[attrs.textAlign] } : {}),
                    children: await inline(at.bold ? (node.content || []).map((n) => ({ ...n, marks: [...(n.marks || []), { type: 'bold' }] })) : node.content, at.width),
                }));
            }
        }
        return out;
    };

    const list = async (node, at) => {
        const out = [];
        const level = Math.min(8, at.level ?? 0);
        const start = Number(node.attrs?.start) || 1;
        lists += 1;
        const instance = lists;
        if (node.type === 'orderedList') starts.add(start);
        const inside = at.indent + STEP;
        for (const item of node.content || []) {
            const [first, ...rest] = item.content || [];
            const lead = first?.type === 'paragraph' ? first : null;
            const children = lead ? await inline(lead.content, at.width) : [];
            out.push(new Paragraph({
                spacing: { after: 60 },
                indent: { left: inside, hanging: STEP },
                ...(at.quote ? { border: { left: { ...border('A1A1AA', 12), space: 10 } } } : {}),
                ...(node.type === 'taskList' ? {} : { numbering: { reference: node.type === 'orderedList' ? `numbers-${start}` : 'bullets', level, instance } }),
                children: node.type === 'taskList'
                    ? [new CheckBox({ checked: Boolean(item.attrs?.checked), checkedState: { value: '2612', font: 'MS Gothic' }, uncheckedState: { value: '2610', font: 'MS Gothic' } }), new TextRun('\t'), ...children]
                    : children,
            }));
            out.push(...await blocks(lead ? rest : item.content, { ...at, indent: inside, level: level + 1, width: at.width - STEP / 15 }));
        }
        return out;
    };

    const table = async (node, at) => {
        const rows = node.content || [];
        const columns = Math.max(1, ...rows.map((row) => (row.content || []).reduce((n, cell) => n + (cell.attrs?.colspan || 1), 0)));
        const width = TEXT_WIDTH - at.indent;
        const column = Math.floor(width / columns);
        return new Table({
            width: { size: column * columns, type: WidthType.DXA },
            columnWidths: Array(columns).fill(column),
            ...(at.indent ? { indent: { size: at.indent, type: WidthType.DXA } } : {}),
            rows: await Promise.all(rows.map(async (row) => new TableRow({
                cantSplit: true,
                tableHeader: (row.content || []).length > 0 && row.content.every((cell) => cell.type === 'tableHeader'),
                children: await Promise.all((row.content || []).map(async (cell) => {
                    const span = cell.attrs?.colspan || 1;
                    const header = cell.type === 'tableHeader';
                    const children = await blocks(cell.content, { indent: 0, bold: header, width: Math.floor((column * span) / 15) - 16 });
                    return new TableCell({
                        columnSpan: span,
                        rowSpan: cell.attrs?.rowspan || 1,
                        width: { size: column * span, type: WidthType.DXA },
                        margins: { top: 60, bottom: 20, left: 120, right: 120 },
                        borders: Object.fromEntries(['top', 'bottom', 'left', 'right'].map((side) => [side, { style: BorderStyle.SINGLE, size: 4, color: LINE }])),
                        ...(header ? { shading: { type: ShadingType.CLEAR, fill: 'F4F4F5' } } : {}),
                        children: children.length ? children : [new Paragraph('')],
                    });
                })),
            }))),
        });
    };

    const first = source.content?.find((node) => plain(node).trim() || node.type === 'image');
    const titled = first?.type === 'heading' && plain(first).trim().toLowerCase() === String(title || '').trim().toLowerCase();
    const cell = (text) => ({ type: 'tableCell', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] });
    const at = { indent: 0, width: TEXT_PX };
    const children = [
        ...(title ? [new Paragraph({ heading: HeadingLevel.TITLE, children: [new TextRun(title)] })] : []),
        ...(details.length ? await blocks([{ type: 'table', content: details.map(([label, value]) => ({ content: [{ ...cell(label), type: 'tableHeader' }, cell(value)] })) }], at) : []),
        // The title is written once, whether the text repeats it or not.
        ...await blocks((source.content || []).filter((node) => !titled || node !== first), at),
    ];

    const heading = (size, before, after) => ({
        run: { font: 'Georgia', size, bold: false, color: '18181B' },
        paragraph: { spacing: { before, after }, keepNext: true },
    });
    const levels = (level) => Array.from({ length: 9 }, (_, i) => ({ level: i, alignment: AlignmentType.LEFT, ...level(i) }));
    const doc = new Document({
        title,
        creator: '',
        styles: {
            default: {
                document: { run: { font: 'Calibri', size: 22, color: '27272A', language: { value: lang } }, paragraph: { spacing: { after: 140, line: 276 } } },
                title: heading(48, 0, 240),
                heading1: heading(36, 360, 140),
                heading2: heading(28, 300, 120),
                heading3: heading(24, 240, 100),
                hyperlink: { run: { color: '1D4ED8', underline: {} } },
            },
        },
        numbering: {
            config: [
                { reference: 'bullets', levels: levels((i) => ({ format: LevelFormat.BULLET, text: ['•', '◦', '▪'][i % 3] })) },
                ...[...starts].map((start) => ({
                    reference: `numbers-${start}`,
                    levels: levels((i) => ({ format: [LevelFormat.DECIMAL, LevelFormat.LOWER_LETTER, LevelFormat.LOWER_ROMAN][i % 3], text: `%${i + 1}.`, start })),
                })),
            ],
        },
        sections: [{
            properties: { page: { size: PAGE, margin: { top: MARGIN, right: MARGIN, bottom: MARGIN, left: MARGIN } } },
            footers: { default: new Footer({ children: [new Paragraph({ alignment: AlignmentType.CENTER, children: [new TextRun({ children: [PageNumber.CURRENT, ' / ', PageNumber.TOTAL_PAGES], size: 18, color: MUTED })] })] }) },
            children: children.length ? children : [new Paragraph('')],
        }],
    });
    return { doc, missing };
}

const svgAddress = (svg) => `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`;

/** Draws a picture as a PNG: Word reads neither WebP nor, in its older versions, SVG. */
async function drawPicture({ src, svg, mermaid }) {
    try {
        let address = svg ? svgAddress(svg) : src;
        if (mermaid) {
            const engine = await import('mermaid').then((m) => m.default || m);
            // Texts of SVG: those of HTML cannot be drawn in a picture.
            engine.initialize({ startOnLoad: false, securityLevel: 'strict', theme: 'neutral', htmlLabels: false, flowchart: { htmlLabels: false } });
            const parsed = new DOMParser().parseFromString((await engine.render(`docx-${crypto.randomUUID()}`, mermaid)).svg, 'image/svg+xml').documentElement;
            // Without a size of its own, a picture of 100 % of nothing.
            const [, , w, h] = parsed.getAttribute('viewBox').split(/[\s,]+/);
            parsed.setAttribute('width', w);
            parsed.setAttribute('height', h);
            address = svgAddress(new XMLSerializer().serializeToString(parsed));
        }
        const img = new Image();
        img.crossOrigin = 'anonymous';
        img.src = address;
        await img.decode();
        const { naturalWidth: width, naturalHeight: height } = img;
        // Drawn twice as fine as shown when it is a drawing, never more than 2 400 px wide.
        const scale = Math.min(address.startsWith('data:image/svg') ? 2 : 1, 2400 / width);
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(width * scale);
        canvas.height = Math.round(height * scale);
        canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise((done) => { canvas.toBlob(done, 'image/png'); });
        return blob ? { data: await blob.arrayBuffer(), width, height } : null;
    } catch {
        return null;
    }
}

/** The Word file, and how many of its pictures could not be read. */
export async function exportDocx(content, title, details) {
    const { doc, missing } = await documentToDocx(content, title, drawPicture, details);
    return { blob: await Packer.toBlob(doc), missing };
}
