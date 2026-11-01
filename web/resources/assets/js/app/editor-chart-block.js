'use strict';

import { Node } from '@tiptap/core';
import { __, p__ } from '../base/translate';

/**
 * A chart of a table of the page (e11): bars, lines or a pie, drawn again
 * whenever the table changes. The block keeps which table (its id), the kind
 * and the columns shown; the numbers stay in the table.
 */
export const CHART_KINDS = [
    ['bar', 'ti-chart-bar', () => __('Bars')],
    ['line', 'ti-chart-line', () => p__('chart', 'Lines')],
    ['pie', 'ti-chart-pie', () => __('Pie')],
];

const plain = html => {
    const holder = document.createElement('div');
    holder.innerHTML = String(html ?? '');
    return holder.textContent.replace(/ /g, ' ').trim();
};

/** « 2 000 € », « 1,5 », « 12.5% » as a number; null for text. */
export function cellNumber(text) {
    const raw = String(text ?? '').replace(/[\s  ]/g, '');
    if (!/\d/.test(raw) || /[a-zA-Z]{2,}/.test(raw.replace(/[€$£%]|k€|m€/gi, ''))) return null;
    let digits = raw.replace(/[^\d,.-]/g, '');
    const comma = digits.lastIndexOf(',');
    const dot = digits.lastIndexOf('.');
    if (comma > dot) {
        digits = digits.replace(/\./g, '').replace(',', '.');
    } else if (dot > comma && comma >= 0) {
        digits = digits.replace(/,/g, '');
    }
    const value = Number.parseFloat(digits);
    return Number.isFinite(value) ? value : null;
}

/**
 * What a table says as a chart: its first text column names the points, its
 * number columns (or those chosen) give the series. Rows are the table's,
 * header first when it has one.
 */
export function chartSeries(rows = [], { withHeadings = true, values = null } = {}) {
    const cells = rows.map(row => row.map(plain));
    const head = withHeadings ? cells[0] || [] : [];
    const body = withHeadings ? cells.slice(1) : cells;
    const width = Math.max(0, ...cells.map(row => row.length));
    const numeric = [];
    for (let column = 0; column < width; column += 1) {
        const filled = body.filter(row => (row[column] ?? '') !== '');
        if (filled.length > 0 && filled.every(row => cellNumber(row[column]) !== null)) numeric.push(column);
    }
    const label = [...Array(width).keys()].find(column => !numeric.includes(column)) ?? 0;
    const shown = (Array.isArray(values) && values.length ? values.filter(column => numeric.includes(column)) : numeric)
        .filter(column => column !== label);

    return {
        numeric,
        names: Object.fromEntries(numeric.map(column => [column, head[column] || `${__('Column')} ${column + 1}`])),
        labels: body.map((row, index) => row[label] || String(index + 1)),
        series: shown.map(column => ({
            name: head[column] || `${__('Column')} ${column + 1}`,
            column,
            data: body.map(row => cellNumber(row[column]) ?? 0),
        })),
    };
}

/** The rows of a table node of the page, header first, as stored. */
function tableRows(table) {
    const rows = [];
    table?.forEach(row => {
        const cells = [];
        row.forEach(cell => cells.push(cell.textContent));
        rows.push(cells);
    });
    return { rows, withHeadings: table?.firstChild?.firstChild?.type.name === 'tableHeader' };
}

/** A theme colour as #rrggbb: ApexCharts reads neither « rgb(0 0 0) » nor oklch. */
function color(name) {
    const value = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
    const context = document.createElement('canvas').getContext('2d');
    if (!value || !context) return '#888888';
    context.fillStyle = '#888888';
    context.fillStyle = value;
    return context.fillStyle;
}

export const ChartNode = Node.create({
    name: 'chartBlock',
    group: 'block',
    atom: true,
    draggable: true,

    addAttributes() {
        return {
            data: {
                default: {},
                parseHTML: (element) => {
                    try {
                        return JSON.parse(element.getAttribute('data-chart') || '{}');
                    } catch {
                        return {};
                    }
                },
                renderHTML: attributes => ({ 'data-chart': JSON.stringify(attributes.data || {}) }),
            },
        };
    },

    parseHTML() {
        return [{ tag: 'div[data-chart]' }];
    },

    renderHTML({ HTMLAttributes }) {
        return ['div', HTMLAttributes];
    },

    addNodeView() {
        return ({ node, getPos, editor }) => {
            let data = node.attrs.data || {};
            let chart = null;
            let drawn = '';
            let frame = null;

            const dom = document.createElement('div');
            dom.className = 'avata-editor-chart box my-3 flex flex-col gap-2 p-3';
            dom.contentEditable = 'false';

            const bar = document.createElement('div');
            bar.className = 'flex flex-wrap items-center gap-1';
            const plot = document.createElement('div');
            plot.className = 'w-full';
            const note = document.createElement('p');
            note.className = 'text-sm text-content-dimmed';
            dom.append(bar, plot, note);

            const save = (patch) => {
                const pos = getPos();
                if (typeof pos === 'number') {
                    editor.view.dispatch(editor.state.tr.setNodeAttribute(pos, 'data', { ...data, ...patch }));
                }
            };
            const iconButton = (icon, label, active, onClick) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = `flex size-8 items-center justify-center rounded-lg transition-colors hover:bg-intermediate hover:text-intermediate-content${active ? ' bg-intermediate text-content' : ' text-content-dimmed'}`;
                button.setAttribute('aria-label', label);
                button.title = label;
                button.innerHTML = `<i class="ti ${icon} text-lg" aria-hidden="true"></i>`;
                button.addEventListener('click', onClick);
                return button;
            };

            const source = () => {
                let found = null;
                editor.state.doc.forEach((child) => {
                    if (!found && child.type.name === 'table' && child.attrs.blockId === data.source) found = child;
                });
                return found;
            };

            const draw = async () => {
                const table = source();
                if (!table) {
                    chart?.destroy();
                    chart = null;
                    drawn = '';
                    plot.hidden = true;
                    bar.replaceChildren();
                    note.textContent = __('The table of this chart is no longer in the page.');
                    return;
                }

                const { rows, withHeadings } = tableRows(table);
                const kind = ['bar', 'line', 'pie'].includes(data.kind) ? data.kind : 'bar';
                const { numeric, names, labels, series: all } = chartSeries(rows, { withHeadings, values: data.values });
                // A pie shows one column: the first of those chosen.
                const series = kind === 'pie' ? all.slice(0, 1) : all;
                plot.hidden = series.length === 0;
                note.textContent = series.length === 0 ? __('The table has no column of numbers to draw.') : '';

                // Its settings, as icons: the kind, then the number columns shown.
                if (editor.isEditable) {
                    bar.replaceChildren(
                        ...CHART_KINDS.map(([key, icon, label]) => iconButton(icon, label(), key === kind, () => save({ kind: key }))),
                        ...(numeric.length > 1 ? [Object.assign(document.createElement('span'), { className: 'mx-1 h-5 w-px bg-line-dimmed' })] : []),
                        ...(numeric.length > 1 ? numeric.map((column) => {
                            const on = series.some(item => item.column === column);
                            const chip = document.createElement('button');
                            chip.type = 'button';
                            chip.className = `rounded-lg px-2 py-1 text-xs transition-colors hover:bg-intermediate${on ? ' bg-intermediate text-content' : ' text-content-dimmed line-through'}`;
                            chip.textContent = names[column];
                            chip.addEventListener('click', () => {
                                const current = series.map(item => item.column);
                                const next = kind === 'pie'
                                    ? [column]
                                    : on ? current.filter(item => item !== column) : [...current, column].sort((a, b) => a - b);
                                if (next.length) save({ values: next });
                            });
                            return chip;
                        }) : []),
                    );
                }

                const key = JSON.stringify([kind, labels, series]);
                if (series.length === 0 || key === drawn) return;
                drawn = key;

                const ApexCharts = (await import('apexcharts')).default;
                const ink = color('--color-content');
                // Light text means a dark theme, whatever class the page carries (02/10: a light tooltip, light text on it).
                const darkTheme = parseInt(ink.slice(1, 3), 16) > 127;
                const options = {
                    chart: { type: kind === 'pie' ? 'donut' : kind, height: 280, fontFamily: 'inherit', foreColor: color('--color-content-dimmed'), toolbar: { show: false }, zoom: { enabled: false }, animations: { speed: 200 } },
                    // Shades of the text's colour, light or dark theme alike: the numbers, not a rainbow.
                    theme: { monochrome: { enabled: true, color: ink, shadeTo: darkTheme ? 'dark' : 'light', shadeIntensity: 0.55 } },
                    legend: { show: kind === 'pie' || series.length > 1, labels: { colors: color('--color-content') } },
                    dataLabels: { enabled: false },
                    grid: { borderColor: color('--color-line-dimmed') },
                    yaxis: { labels: { formatter: value => new Intl.NumberFormat(document.documentElement.lang || undefined, { notation: 'compact', maximumFractionDigits: 1 }).format(value) } },
                    plotOptions: { bar: { borderRadius: 4, borderRadiusApplication: 'end', columnWidth: '60%' } },
                    stroke: { width: kind === 'line' ? 2 : 0, curve: 'smooth' },
                    tooltip: { theme: darkTheme ? 'dark' : 'light' },
                    ...(kind === 'pie'
                        ? { series: series[0].data, labels }
                        : { series: series.map(({ name, data: points }) => ({ name, data: points })), xaxis: { categories: labels } }),
                };

                if (!dom.isConnected) return;
                chart?.destroy();
                chart = new ApexCharts(plot, options);
                chart.render();
            };

            const schedule = () => {
                cancelAnimationFrame(frame);
                frame = requestAnimationFrame(() => draw());
            };
            editor.on('update', schedule);
            schedule();

            return {
                dom,
                stopEvent: event => Boolean(event.target?.closest?.('button')),
                ignoreMutation: () => true,
                update: (updated) => {
                    if (updated.type !== node.type) return false;
                    node = updated;
                    data = updated.attrs.data || {};
                    schedule();
                    return true;
                },
                destroy: () => {
                    editor.off('update', schedule);
                    cancelAnimationFrame(frame);
                    chart?.destroy();
                },
            };
        };
    },
});

export const CHART_BLOCK = {
    nodeName: ChartNode.name,
    toHtml: (block, id) => `<div${id} data-chart="${JSON.stringify(block.data || {}).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;')}"></div>`,
    fromNode: node => ({ ...node.attrs.data }),
};

/** What a chart block keeps: its table, its kind, the columns shown. */
export function chartStoredData(data = {}) {
    const source = String(data.source || '').slice(0, 100);
    if (!source) return null;
    const values = (Array.isArray(data.values) ? data.values : [])
        .map(Number)
        .filter(column => Number.isInteger(column) && column >= 0 && column < 50)
        .slice(0, 10);
    return {
        source,
        kind: ['bar', 'line', 'pie'].includes(data.kind) ? data.kind : 'bar',
        ...(values.length ? { values } : {}),
    };
}
