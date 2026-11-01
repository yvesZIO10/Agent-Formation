import { describe, expect, it } from 'vitest';

import {
    aggregateFindings,
    compareFingerprintSets,
    migrateLegacyFingerprints,
    normalizeMessage,
    parsePhpcsReport,
    parsePhpmdReport,
    parsePhpStanReport,
    parseStderrFindings,
    renderMarkdown,
} from '../../scripts/static-debt-gate.mjs';

function asBaseline(fingerprints) {
    return fingerprints.map(item => ({
        id: item.id,
        category: item.category,
        file: item.file,
        rule: item.rule,
        message: item.message,
        maxCount: item.count,
    }));
}

describe('static-analysis report normalization', () => {
    const root = '/workspace/avatawork';

    it('parses PHPStan violations and repository-normalizes paths', () => {
        const report = JSON.stringify({
            totals: { errors: 0, file_errors: 1 },
            files: {
                '/workspace/avatawork/src/Example.php': {
                    errors: 1,
                    messages: [{
                        message: 'Unknown property in /workspace/avatawork/src/Example.php',
                        line: 14,
                        ignorable: true,
                        identifier: 'property.notFound',
                    }],
                },
            },
            errors: [],
        });

        expect(parsePhpStanReport(report, root)).toEqual([{
            tool: 'phpstan',
            category: 'violation',
            file: 'src/Example.php',
            rule: 'property.notFound',
            message: 'Unknown property in <repo>/src/Example.php',
            line: 14,
        }]);
    });

    it('parses PHPCS error and warning severities without suppressing either', () => {
        const report = JSON.stringify({
            totals: { errors: 1, warnings: 1, fixable: 1 },
            files: {
                'src/Example.php': {
                    errors: 1,
                    warnings: 1,
                    messages: [
                        { message: 'Spacing error', source: 'PSR12.Spacing', type: 'ERROR', line: 2, column: 4 },
                        { message: 'Compatibility warning', source: 'PHPCompatibility.Syntax', type: 'WARNING', line: 8, column: 1 },
                    ],
                },
            },
        });

        expect(parsePhpcsReport(report, root).map(item => item.category)).toEqual([
            'violation:error',
            'violation:warning',
        ]);
    });

    it('keeps PHPMD processing errors as first-class debt', () => {
        const report = JSON.stringify({
            version: '2.15.0',
            timestamp: 'ignored',
            files: [{
                file: '/workspace/avatawork/src/Service.php',
                violations: [{
                    beginLine: 11,
                    description: 'The method run() has 107 lines; threshold is 100.',
                    rule: 'ExcessiveMethodLength',
                    ruleSet: 'Code Size Rules',
                }],
            }],
            errors: [{
                fileName: '/workspace/avatawork/src/Broken.php',
                message: 'Unexpected token while parsing /workspace/avatawork/src/Broken.php',
            }],
        });
        const findings = parsePhpmdReport(report, root);

        expect(findings).toHaveLength(2);
        expect(findings[0].message).toBe('The method run() has <number> lines; threshold is <number>.');
        expect(findings[1]).toMatchObject({
            tool: 'phpmd',
            category: 'tool-error',
            file: 'src/Broken.php',
            rule: 'processing-error',
            message: 'Unexpected token while parsing <repo>/src/Broken.php',
        });
    });

    it('removes ANSI, root differences and unstable whitespace from messages', () => {
        expect(normalizeMessage('\u001b[31mFailure\u001b[0m  at\n/workspace/avatawork/src/A.php', root))
            .toBe('Failure at <repo>/src/A.php');
    });

    it('produces the same root token for Windows analyzer paths', () => {
        expect(normalizeMessage(
            'Failure at C:\\workspace\\avatawork\\src\\A.php',
            'C:\\workspace\\avatawork'
        )).toBe('Failure at <repo>/src/A.php');
    });

    it('ignores only PHPStan configuration chatter while retaining new stderr diagnostics', () => {
        const stderr = [
            'Note: Using configuration file /workspace/avatawork/phpstan.neon.dist.',
            'Unexpected analyzer warning',
        ].join('\n');

        expect(parseStderrFindings('phpstan', stderr, root)).toMatchObject([{
            tool: 'phpstan',
            category: 'tool-stderr',
            message: 'Unexpected analyzer warning',
        }]);
    });
});

describe('static-analysis debt cap comparison', () => {
    const first = {
        tool: 'phpcs',
        category: 'violation:error',
        file: 'src/A.php',
        rule: 'PSR12.Rule',
        message: 'Existing finding',
        line: 4,
    };

    it('allows findings to decrease or disappear', () => {
        const baselineCurrent = aggregateFindings([first, { ...first, line: 8 }]);
        const reducedCurrent = aggregateFindings([first]);
        const comparison = compareFingerprintSets(asBaseline(baselineCurrent), reducedCurrent);

        expect(comparison.regressions).toEqual([]);
        expect(comparison.reductions).toMatchObject([{
            type: 'count-reduction',
            baselineCount: 2,
            currentCount: 1,
        }]);
    });

    it('fails when an acknowledged fingerprint count increases', () => {
        const baselineCurrent = aggregateFindings([first]);
        const increasedCurrent = aggregateFindings([first, { ...first, line: 12 }]);
        const comparison = compareFingerprintSets(asBaseline(baselineCurrent), increasedCurrent);

        expect(comparison.regressions).toMatchObject([{
            type: 'count-increase',
            baselineCount: 1,
            currentCount: 2,
        }]);
    });

    it('fails on a new rule/message fingerprint even when total count is unchanged', () => {
        const baselineCurrent = aggregateFindings([first]);
        const changedCurrent = aggregateFindings([{ ...first, rule: 'Security.NewRule', message: 'New finding' }]);
        const comparison = compareFingerprintSets(asBaseline(baselineCurrent), changedCurrent);

        expect(comparison.regressions).toMatchObject([{
            type: 'new-fingerprint',
            baselineCount: 0,
            currentCount: 1,
            rule: 'Security.NewRule',
        }]);
        expect(comparison.reductions).toHaveLength(1);
    });

    it('fails if an additional PHPMD parser error appears', () => {
        const knownError = {
            tool: 'phpmd',
            category: 'tool-error',
            file: 'src/Known.php',
            rule: 'processing-error',
            message: 'Known parse error',
        };
        const newError = { ...knownError, file: 'src/New.php', message: 'New parse error' };
        const baselineCurrent = aggregateFindings([knownError]);
        const comparison = compareFingerprintSets(asBaseline(baselineCurrent), aggregateFindings([knownError, newError]));

        expect(comparison.regressions).toMatchObject([{
            type: 'new-fingerprint',
            file: 'src/New.php',
            rule: 'processing-error',
        }]);
    });

    it('migrates PHPMD numeric metrics without changing accepted finding counts', () => {
        const legacy = [
            {
                id: 'legacy-a',
                category: 'violation',
                file: 'src/A.php',
                rule: 'Code Size Rules/ExcessiveMethodLength',
                message: 'The method run() has 101 lines; threshold is 100.',
                maxCount: 1,
            },
            {
                id: 'legacy-b',
                category: 'violation',
                file: 'src/A.php',
                rule: 'Code Size Rules/ExcessiveMethodLength',
                message: 'The method run() has 107 lines; threshold is 100.',
                maxCount: 2,
            },
        ];
        const migrated = migrateLegacyFingerprints('phpmd', legacy);

        expect(migrated).toHaveLength(1);
        expect(migrated[0]).toMatchObject({
            message: 'The method run() has <number> lines; threshold is <number>.',
            maxCount: 3,
        });
    });
});

describe('static-analysis report rendering', () => {
    it('confirms complete PHPMD parser coverage after the error baseline is removed', () => {
        const report = {
            status: 'pass',
            contextErrors: [],
            regressions: [],
            reductions: [],
            tools: {
                phpstan: reportTool(),
                phpcs: reportTool(),
                phpmd: reportTool(),
            },
        };

        const markdown = renderMarkdown(report, 'baseline-hash');

        expect(markdown).toContain(
            'PHPMD reports no processing error in either the baseline or this run',
        );
        expect(markdown).not.toContain('Remove obsolete PHPMD error fingerprints');
    });
});

function reportTool() {
    return {
        baselineFindingCap: 0,
        currentFindingCount: 0,
        baselineFingerprintCount: 0,
        currentFingerprintCount: 0,
        baselineToolErrorCount: 0,
        currentToolErrorCount: 0,
        regressionCount: 0,
        reductionCount: 0,
    };
}
