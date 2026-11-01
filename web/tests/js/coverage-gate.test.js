import { describe, expect, it } from 'vitest';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { compare, parseClover, renderSummary, summarize } from '../../scripts/coverage-gate.mjs';

const file = (name, statements, covered) => `
    <file name="/work/repo/src/${name}">
      <class name="X" namespace="global">
        <metrics complexity="1" methods="9" coveredmethods="9" conditionals="0" coveredconditionals="0" statements="999" coveredstatements="999" elements="0" coveredelements="0"/>
      </class>
      <metrics loc="10" ncloc="10" classes="1" methods="1" coveredmethods="0" conditionals="0" coveredconditionals="0" statements="${statements}" coveredstatements="${covered}" elements="0" coveredelements="0"/>
    </file>`;

const clover = `<?xml version="1.0"?><coverage><project timestamp="1">
${file('Billing/Domain/Order.php', 80, 20)}
${file('Billing/Infrastructure/Gateway.php', 20, 20)}
${file('User/Application/PrivacyExporter.php', 100, 50)}
${file('samples.php', 10, 0)}
</project></coverage>`;

describe('coverage gate', () => {
    it('counts the lines of each file once, grouped by module', () => {
        const { total, modules } = parseClover(clover);

        expect(total).toEqual({ lines: 210, covered: 90 });
        expect(modules.Billing).toEqual({ lines: 100, covered: 40 });
        expect(modules.User).toEqual({ lines: 100, covered: 50 });
        expect(modules['(root)']).toEqual({ lines: 10, covered: 0 });
    });

    it('reports percentages and the topics spread over several modules', () => {
        const summary = summarize(clover);

        expect(summary.total.percent).toBe(42.86);
        expect(summary.modules.Billing.percent).toBe(40);
        expect(summary.topics.Privacy).toEqual({ lines: 100, covered: 50, percent: 50 });
        expect(summary.topics.Migration.lines).toBe(0);
    });

    it('passes when coverage is unchanged or within the tolerance', () => {
        const current = summarize(clover);

        expect(compare(current, { total: { percent: 42.86 } }).status).toBe('pass');
        expect(compare(current, { total: { percent: 42.9 } }).status).toBe('pass');
    });

    it('fails when coverage falls', () => {
        const verdict = compare(summarize(clover), { total: { percent: 45 } });

        expect(verdict.status).toBe('fail');
        expect(verdict.drop).toBe(2.14);
        expect(verdict.message).toContain('fell from 45 % to 42.86 %');
    });

    it('asks to raise the baseline when coverage rises', () => {
        const verdict = compare(summarize(clover), { total: { percent: 40 } });

        expect(verdict.status).toBe('pass');
        expect(verdict.message).toContain('raise the baseline');
    });

    it('honours the tolerance recorded in the baseline', () => {
        const current = summarize(clover);

        expect(compare(current, { tolerance: 0, total: { percent: 42.87 } }).status).toBe('fail');
        expect(compare(current, { tolerance: 3, total: { percent: 45 } }).status).toBe('pass');
    });

    it('renders the priority modules of the remediation plan', () => {
        const current = summarize(clover);
        const summary = renderSummary(current, current, compare(current, current));

        expect(summary).toContain('| **Total** | 42.86 % | 90 / 210 | 42.86 % |');
        expect(summary).toContain('| Billing | 40 % | 40 / 100 | 40 % |');
        expect(summary).toContain('| Privacy | 50 % |');
    });

    it('reports without judging while the baseline is still to measure (merge with the V5.1)', () => {
        const dir = mkdtempSync(path.join(tmpdir(), 'coverage-gate-'));
        const cloverPath = path.join(dir, 'clover.xml');
        const baselinePath = path.join(dir, 'baseline.json');
        const summaryPath = path.join(dir, 'summary.md');
        writeFileSync(cloverPath, clover);
        writeFileSync(baselinePath, JSON.stringify({ schemaVersion: 1, tolerance: 0.05, pending: true }));

        const out = execFileSync(process.execPath, [
            'scripts/coverage-gate.mjs', '--check',
            '--clover', cloverPath, '--baseline', baselinePath, '--summary', summaryPath,
        ], { encoding: 'utf8' });

        expect(out).toContain('baseline still to record');
        expect(readFileSync(summaryPath, 'utf8')).toContain('baseline still to record');
    });
});
