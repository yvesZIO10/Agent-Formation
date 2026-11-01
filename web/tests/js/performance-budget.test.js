import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { afterEach, describe, expect, it } from 'vitest';
import { evaluatePerformanceBudgets } from '../../scripts/qa-performance.mjs';

const temporaryDirectories = [];

afterEach(() => {
    temporaryDirectories.splice(0).forEach((directory) => {
        fs.rmSync(directory, { recursive: true, force: true });
    });
});

function fixture() {
    const rootDirectory = fs.mkdtempSync(path.join(os.tmpdir(), 'avatawork-performance-'));
    temporaryDirectories.push(rootDirectory);
    const publicDirectory = path.join(rootDirectory, 'public');
    const manifestDirectory = path.join(publicDirectory, '.vite');
    const assetsDirectory = path.join(publicDirectory, 'assets');
    fs.mkdirSync(manifestDirectory, { recursive: true });
    fs.mkdirSync(assetsDirectory, { recursive: true });

    const assets = {
        'assets/base.js': crypto.randomBytes(384),
        'assets/app.js': crypto.randomBytes(384),
        'assets/shared.js': crypto.randomBytes(256),
        'assets/visual-studio.js': crypto.randomBytes(512),
        'assets/style.css': crypto.randomBytes(256),
        'assets/icons.css': crypto.randomBytes(128),
    };
    for (const [name, contents] of Object.entries(assets)) {
        fs.writeFileSync(path.join(publicDirectory, name), contents);
    }

    const manifest = {
        shared: { file: 'assets/shared.js' },
        base: { file: 'assets/base.js', imports: ['shared'], isEntry: true },
        app: { file: 'assets/app.js', imports: ['shared'], isEntry: true },
        visual: { file: 'assets/visual-studio.js', imports: ['app', 'shared'] },
        style: { file: 'assets/style.css', isEntry: true },
        icons: { file: 'assets/icons.css', isEntry: true },
    };
    const manifestPath = path.join(manifestDirectory, 'manifest.json');
    fs.writeFileSync(manifestPath, JSON.stringify(manifest));

    const config = {
        budgets: {
            universalJsGzipBytes: 4096,
            universalCssGzipBytes: 4096,
            initialFontsAndIconsGzipBytes: 4096,
            individualChunkGzipBytes: 4096,
            visualStudioInitialGzipBytes: 4096,
        },
        entries: {
            universalJs: ['base', 'app'],
            universalCss: ['style'],
            initialIcons: ['icons'],
            visualStudio: 'visual',
        },
        remoteFontReservationGzipBytes: 0,
        chunkExceptions: [],
    };

    return { rootDirectory, manifestPath, config };
}

describe('Vite performance budget gate', () => {
    it('deduplicates synchronous imports across universal entries', () => {
        const setup = fixture();
        const report = evaluatePerformanceBudgets({ ...setup, checkSourceContracts: false });

        expect(report.pass).toBe(true);
        expect(report.metrics.universalJs.files.map((item) => item.file)).toEqual([
            'assets/app.js',
            'assets/base.js',
            'assets/shared.js',
        ]);
        expect(report.metrics.visualStudioInitial.files.map((item) => item.file)).toEqual([
            'assets/visual-studio.js',
        ]);
    });

    it('fails when a gzip budget is exceeded without an exception', () => {
        const setup = fixture();
        setup.config.budgets.universalJsGzipBytes = 1;
        setup.config.budgets.individualChunkGzipBytes = 1;
        const report = evaluatePerformanceBudgets({ ...setup, checkSourceContracts: false });

        expect(report.pass).toBe(false);
        expect(report.metrics.universalJs.pass).toBe(false);
        expect(report.metrics.individualChunks.oversized.length).toBeGreaterThan(0);
        expect(report.errors).toContain('universalJs exceeds its performance budget.');
    });

    it('wires the gate after the production build in CI', () => {
        const packageJson = JSON.parse(fs.readFileSync(path.join(process.cwd(), 'package.json'), 'utf8'));
        const workflow = fs.readFileSync(path.join(process.cwd(), '.github/workflows/ci.yml'), 'utf8');
        const buildPosition = workflow.indexOf('npm run build');
        const gatePosition = workflow.indexOf('npm run qa:performance');

        expect(packageJson.scripts['qa:performance']).toBe('node scripts/qa-performance.mjs');
        expect(packageJson.scripts['test:e2e:performance']).toContain('performance.spec.ts');
        expect(buildPosition).toBeGreaterThan(-1);
        expect(gatePosition).toBeGreaterThan(buildPosition);
    });
});
