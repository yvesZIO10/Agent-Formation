// @vitest-environment jsdom

import { describe, expect, it } from 'vitest';

import { cellNumber, chartSeries, chartStoredData } from '../../resources/assets/js/app/editor-chart-block.js';

describe('a chart of a table of the page', () => {
    it('reads the numbers people write in a budget', () => {
        expect(cellNumber('2 000 €')).toBe(2000);
        expect(cellNumber('1,5')).toBe(1.5);
        expect(cellNumber('12.5 %')).toBe(12.5);
        expect(cellNumber('1.250,75')).toBe(1250.75);
        expect(cellNumber('Musique')).toBeNull();
        expect(cellNumber('Phase 2')).toBeNull();
    });

    it('names the points by the first text column and draws the number columns, or those chosen', () => {
        const rows = [
            ['Poste', 'Budget', 'Dépensé', 'Note'],
            ['Tournage', '<strong>5 000 €</strong>', '4 200 €', 'ok'],
            ['Musique', '2 000 €', '2 000 €', ''],
        ];

        const all = chartSeries(rows);
        expect(all.labels).toEqual(['Tournage', 'Musique']);
        expect(all.series.map(item => [item.name, item.data])).toEqual([['Budget', [5000, 2000]], ['Dépensé', [4200, 2000]]]);

        expect(chartSeries(rows, { values: [2] }).series.map(item => item.name)).toEqual(['Dépensé']);
    });

    it('keeps its table, its kind and the columns shown, nothing else', () => {
        expect(chartStoredData({ source: 'tbl1', kind: 'pie', values: [1, '2', -1, 99], title: 'x' })).toEqual({ source: 'tbl1', kind: 'pie', values: [1, 2] });
        expect(chartStoredData({ source: 'tbl1', kind: 'radar' })).toEqual({ source: 'tbl1', kind: 'bar' });
        expect(chartStoredData({ kind: 'bar' })).toBeNull();
    });
});
