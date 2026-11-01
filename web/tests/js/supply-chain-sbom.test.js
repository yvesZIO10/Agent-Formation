import { readFile } from 'node:fs/promises';
import path from 'node:path';

import { beforeAll, describe, expect, it } from 'vitest';

import {
    generateBomFromFiles,
    serializeBom,
    validateBom,
    verifyNpmManifestLock,
} from '../../scripts/generate-sbom.mjs';
import {
    validateImagePins,
    validateWorkflowPins,
    validateWorkflowSecurity,
    validateWorkflowServiceImages,
} from '../../scripts/verify-supply-chain.mjs';

const repositoryRoot = path.resolve(import.meta.dirname, '../..');

describe('deterministic CycloneDX lockfile SBOM', () => {
    let bom;

    beforeAll(async () => {
        bom = await generateBomFromFiles(repositoryRoot);
    });

    it('generates byte-for-byte identical output from unchanged lockfiles', async () => {
        const regenerated = await generateBomFromFiles(repositoryRoot);

        expect(serializeBom(regenerated)).toBe(serializeBom(bom));
    });

    it('contains one valid dependency graph node for every component and the root', () => {
        expect(validateBom(bom)).toEqual([]);
        expect(bom.$schema).toBe('http://cyclonedx.org/schema/bom-1.7.schema.json');
        expect(bom.dependencies).toHaveLength(bom.components.length + 1);
        expect(bom.metadata.component).toMatchObject({
            name: 'avatawork',
            version: '5.1.0',
            purl: 'pkg:generic/avatawork@5.1.0',
        });
        expect(bom).not.toHaveProperty('serialNumber');
        expect(bom.metadata).not.toHaveProperty('timestamp');
    });

    it('represents both Composer and npm packages with package URLs and lock integrity', () => {
        const composerComponent = bom.components.find(component => component.purl.startsWith('pkg:composer/psr/log@'));
        const npmComponent = bom.components.find(component => component.purl.startsWith('pkg:npm/react@'));

        expect(composerComponent).toMatchObject({
            group: 'psr',
            name: 'log',
            scope: 'required',
        });
        expect(npmComponent).toMatchObject({
            name: 'react',
            scope: 'required',
        });
        expect(npmComponent.hashes?.some(hash => hash.alg === 'SHA-512')).toBe(true);
    });

    it('detects package.json and package-lock.json root drift', async () => {
        const [manifest, lock] = await Promise.all([
            readFile(path.join(repositoryRoot, 'package.json'), 'utf8').then(JSON.parse),
            readFile(path.join(repositoryRoot, 'package-lock.json'), 'utf8').then(JSON.parse),
        ]);
        manifest.dependencies.react = '^0.0.0';

        expect(verifyNpmManifestLock(manifest, lock)).toContain(
            'package.json dependencies differs from package-lock.json packages[""] dependencies.'
        );
    });

    it('rejects nondeterministic SBOM metadata', () => {
        const changed = structuredClone(bom);
        changed.metadata.timestamp = '2026-07-15T00:00:00Z';

        expect(validateBom(changed)).toContain(
            'metadata.timestamp is forbidden because this SBOM must be byte-for-byte reproducible.'
        );
    });
});

describe('GitHub Actions supply-chain policy', () => {
    const policy = {
        actions: {
            'actions/checkout': {
                sha: '9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0',
                version: 'v7.0.0',
            },
        },
    };

    it('accepts a reviewed full SHA with its exact version comment', () => {
        const workflow = '    uses: actions/checkout@9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0 # v7.0.0\n';

        expect(validateWorkflowPins(workflow, policy).errors).toEqual([]);
    });

    it('allows a write permission only when the policy lists it for that workflow (C2-12)', () => {
        const workflow = [
            'permissions:',
            '  contents: read',
            'jobs:',
            '  alert:',
            '    permissions:',
            '      issues: write',
        ].join('\n');

        expect(validateWorkflowSecurity(workflow, 'alert.yml')[0]).toContain('"issues" requires an explicit policy review');
        expect(validateWorkflowSecurity(workflow, 'alert.yml', ['issues'])).toEqual([]);
        expect(validateWorkflowSecurity(workflow.replace('issues', 'contents'), 'alert.yml', ['issues'])[0])
            .toContain('"contents" requires');
    });

    it('rejects mutable tags and missing version comments', () => {
        const mutable = '    uses: actions/checkout@v4\n';
        const undocumented = '    uses: actions/checkout@9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0\n';

        expect(validateWorkflowPins(mutable, policy).errors[0]).toContain('not pinned');
        expect(validateWorkflowPins(undocumented, policy).errors[0]).toContain('version comment');
    });

    it('requires service containers to use immutable digests', () => {
        const pinned = '      image: mysql:8.4.10@sha256:ef9038553b7ea407704f16770e407ffd32f5566f125d0d94f63ff736af1d43f8\n';
        const mutable = '      image: mysql:8.4\n';

        expect(validateWorkflowServiceImages(pinned).errors).toEqual([]);
        expect(validateWorkflowServiceImages(mutable).errors[0]).toContain(
            'not pinned by a precise tag and a sha256 digest',
        );
    });
});

describe('container image supply-chain policy', () => {
    const digest = 'sha256:' + 'a'.repeat(64);

    it('accepts images pinned by precise tag and digest, ignoring build stages', () => {
        const dockerfile = [
            `FROM node:24.18.0-alpine@${digest} AS frontend-builder`,
            `FROM php:8.2-fpm-bookworm@${digest}`,
            `COPY --from=composer:2.10.3@${digest} /usr/bin/composer /usr/bin/composer`,
            'COPY --from=frontend-builder /app/public /var/www/html/public',
        ].join('\n');

        const result = validateImagePins(dockerfile, 'Dockerfile');

        expect(result.errors).toEqual([]);
        expect(result.images).toEqual([
            `composer:2.10.3@${digest}`,
            `node:24.18.0-alpine@${digest}`,
            `php:8.2-fpm-bookworm@${digest}`,
        ]);
    });

    it('rejects floating tags, missing digests and latest', () => {
        expect(validateImagePins('FROM node:20-alpine', 'Dockerfile').errors[0]).toContain('not pinned');
        expect(validateImagePins('    image: mysql:8.0\n', 'docker-compose.yml').errors[0]).toContain('not pinned');
        expect(validateImagePins(`    image: phpmyadmin:latest@${digest}\n`, 'docker-compose.yml').errors[0])
            .toContain('latest');
        expect(validateImagePins(`FROM php@${digest}`, 'Dockerfile').errors[0]).toContain('not pinned');
    });

    it('requires workflow service containers to use the Compose database image', () => {
        const production = [`mysql:8.0.46@${digest}`, `php:8.2-fpm-bookworm@${digest}`];
        const workflow = image => [
            'jobs:',
            '  mysql-integration:',
            '    services:',
            '      mysql:',
            `        image: ${image}`,
            '    steps:',
            '      - name: Scan',
            '        with:',
            '          image-ref: avatawork-ci:latest',
        ].join('\n');

        const same = validateWorkflowServiceImages(workflow(`mysql:8.0.46@${digest}`), 'ci.yml', production);
        expect(same.errors).toEqual([]);
        expect(same.images).toEqual([`mysql:8.0.46@${digest}`]);

        const otherDigest = `sha256:${'b'.repeat(64)}`;
        expect(validateWorkflowServiceImages(workflow(`mysql:8.0.47@${digest}`), 'ci.yml', production).errors[0])
            .toContain('differs from');
        expect(validateWorkflowServiceImages(workflow(`mysql:8.0.46@${otherDigest}`), 'ci.yml', production).errors[0])
            .toContain('differs from');
        expect(validateWorkflowServiceImages(workflow('mysql:8.0'), 'ci.yml', production).errors[0])
            .toContain('not pinned');
        expect(validateWorkflowServiceImages(workflow(`redis:7.4.1@${digest}`), 'ci.yml', production).errors)
            .toEqual([]);
    });

    it('pins every image of the CI workflow in docker/ci/Dockerfile so that Dependabot follows it (C2-13)', async () => {
        const workflow = await readFile(path.join(repositoryRoot, '.github/workflows/ci.yml'), 'utf8');
        const tracked = validateImagePins(await readFile(path.join(repositoryRoot, 'docker/ci/Dockerfile'), 'utf8'), 'docker/ci/Dockerfile');
        const used = validateWorkflowServiceImages(workflow, 'ci.yml', tracked.images);

        expect(tracked.errors).toEqual([]);
        expect(used.errors).toEqual([]);
        // MySQL and Semgrep since the V5.1 merge; the S3 test service comes back with object storage.
        expect(used.images.length).toBeGreaterThanOrEqual(2);
        for (const image of used.images) {
            expect(tracked.images).toContain(image);
        }
    });

    it('checks the images that workflows start with docker run', () => {
        const production = [`chrislusf/seaweedfs:4.48@${digest}`];
        const workflow = image => [
            'jobs:',
            '  object-storage-integration:',
            '    env:',
            `      STORAGE_IMAGE: ${image}`,
            '      IMAGE_REF: avatawork-ci:latest',
        ].join('\n');

        const same = validateWorkflowServiceImages(workflow(`chrislusf/seaweedfs:4.48@${digest}`), 'ci.yml', production);
        expect(same.errors).toEqual([]);
        expect(same.images).toEqual([`chrislusf/seaweedfs:4.48@${digest}`]);

        expect(validateWorkflowServiceImages(workflow(`chrislusf/seaweedfs:4.49@${digest}`), 'ci.yml', production).errors[0])
            .toContain('differs from');
        expect(validateWorkflowServiceImages(workflow('chrislusf/seaweedfs:latest'), 'ci.yml', production).errors[0])
            .toContain('not pinned');
    });
});
