<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Services;

use Ai\Domain\Services\RetiredModelPolicy;

use Ai\Domain\ValueObjects\ReasoningProfile;
use ArrayAccess;
use Easy\Container\Attributes\Inject;
use JsonException;
use RuntimeException;
use Shared\Infrastructure\Config\ModelRegistryStorageGuard;
use Shared\Infrastructure\Helpers\AssetHelper;
use Shared\Infrastructure\Security\ModelRegistrySecretCipher;
use Symfony\Component\Filesystem\Filesystem;

class ModelRegistry implements ArrayAccess
{
    private const OPENROUTER_FUSION_MODELS = [
        [
            'custom' => true,
            'type' => 'llm',
            'key' => 'openrouter/fusion:general-budget',
            'name' => 'Fusion Budget',
            'description' => 'OpenRouter Fusion budget preset for multi-model analysis with a lower-cost panel.',
            'provider' => [
                'name' => 'OpenRouter',
            ],
            'enabled' => false,
            'modalities' => [
                'input' => [
                    'text',
                ],
                'output' => [
                    'text',
                ],
            ],
            'capabilities' => [
                'streaming' => true,
                'function_calling' => false,
            ],
            'rates' => [
                [
                    'key' => 'openrouter/fusion:general-budget-input',
                    'type' => 'input',
                    'unit' => 'token',
                ],
                [
                    'key' => 'openrouter/fusion:general-budget-output',
                    'type' => 'output',
                    'unit' => 'token',
                ],
            ],
            'config' => [
                'openrouter_model' => 'openrouter/fusion',
                'fusion_mode' => 'preset',
                'fusion_preset' => 'general-budget',
                'premium' => true,
            ],
        ],
        [
            'custom' => true,
            'type' => 'llm',
            'key' => 'openrouter/fusion:general-high',
            'name' => 'Fusion Quality',
            'description' => 'OpenRouter Fusion quality preset for premium multi-model analysis and expert critique.',
            'provider' => [
                'name' => 'OpenRouter',
            ],
            'enabled' => false,
            'modalities' => [
                'input' => [
                    'text',
                ],
                'output' => [
                    'text',
                ],
            ],
            'capabilities' => [
                'streaming' => true,
                'function_calling' => false,
            ],
            'rates' => [
                [
                    'key' => 'openrouter/fusion:general-high-input',
                    'type' => 'input',
                    'unit' => 'token',
                ],
                [
                    'key' => 'openrouter/fusion:general-high-output',
                    'type' => 'output',
                    'unit' => 'token',
                ],
            ],
            'config' => [
                'openrouter_model' => 'openrouter/fusion',
                'fusion_mode' => 'preset',
                'fusion_preset' => 'general-high',
                'premium' => true,
            ],
        ],
    ];

    private ?array $registry = null;
    private ModelRegistryStorageGuard $storageGuard;
    private Filesystem $filesystem;

    public function __construct(
        private AssetHelper $helper,
        #[Inject('config.dirs.model_registry_root')]
        private string $root,
        private ModelRegistrySecretCipher $secretCipher,
        #[Inject('config.environment')]
        private string $environment = 'install',
        #[Inject('config.security.model_registry_legacy_read_enabled')]
        private string $legacyReadMode = 'disabled',
        ?ModelRegistryStorageGuard $storageGuard = null,
        ?Filesystem $filesystem = null,
    ) {
        $this->storageGuard = $storageGuard
            ?? new ModelRegistryStorageGuard();
        $this->filesystem = $filesystem ?? new Filesystem();
        $this->load();
    }

    /** @see revision() */
    private int $revision = 0;

    public function toArray(): array
    {
        return $this->registry;
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->registry[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->registry[$offset];
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->registry[$offset] = $value;
        $this->revision++;
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->registry[$offset]);
        $this->revision++;
    }

    /**
     * Combien de fois ce registre a changé depuis son chargement.
     *
     * Un service qui indexe le catalogue pour ne pas le reparcourir modèle
     * par modèle compare ce numéro au sien et se refait quand il bouge.
     */
    public function revision(): int
    {
        return $this->revision;
    }

    public function getRegistry(): array
    {
        return $this->registry;
    }

    public function save(): void
    {
        $this->registry['directory'] = RetiredModelPolicy::cleanDirectory($this->registry['directory'] ?? []);
        $this->revision++;
        $stored = $this->storageGuard->containsSecrets($this->registry)
            ? $this->secretCipher->encrypt($this->registry)
            : $this->registry;

        try {
            $encoded = json_encode(
                $stored,
                JSON_THROW_ON_ERROR
                    | JSON_PRETTY_PRINT
                    | JSON_UNESCAPED_UNICODE
                    | JSON_UNESCAPED_SLASHES
                    | JSON_UNESCAPED_LINE_TERMINATORS,
            );
        } catch (JsonException $exception) {
            throw new RuntimeException(
                'The model registry cannot be persisted.',
                previous: $exception,
            );
        }

        $path = $this->root . '/' . self::STORED;
        $this->filesystem->dumpFile($path, $encoded . PHP_EOL);
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->filesystem->chmod($path, 0600);
        }
        // One copy only: the former location is dropped once the new one is written.
        if (is_file($this->root . '/' . self::LEGACY)) {
            $this->filesystem->remove($this->root . '/' . self::LEGACY);
        }
    }

    /**
     * What the admin configured (keys encrypted). It lives in var/, which
     * deployments never overwrite; config/registry/registry.json is still
     * read until the first save moves it.
     */
    public const STORED = 'var/registry/registry.json';
    public const LEGACY = 'config/registry/registry.json';

    public static function storedPath(string $root): string
    {
        $stored = $root . '/' . self::STORED;
        $legacy = $root . '/' . self::LEGACY;

        return !is_file($stored) && is_file($legacy) ? $legacy : $stored;
    }

    /**
     * The models the import catalogs offer, flattened, each with whether this
     * installation already has it and whether it can be imported at all.
     *
     * Two catalogs feed this. import.json holds models of the built-in
     * integrations, always importable. servers.json holds OpenAI-compatible
     * servers and Ollama with their models, importable only once the server
     * they run on is part of the registry.
     *
     * The id is `service/model`: model keys are only unique within their
     * service.
     *
     * @return array<int,array{
     *     id: string, service: string, service_name: string, key: string,
     *     type: ?string, name: string, description: ?string, icon: ?string,
     *     imported: bool, available: bool,
     *     requires: null|array{type: string, name: string}
     * }>
     */
    public function importable(): array
    {
        $directory = $this->registry['directory'] ?? [];

        $existing = [];
        $names = [];
        $icons = [];
        foreach ($directory as $svc) {
            $names[$svc['key']] = $svc['name'] ?? $svc['key'];
            $icons[$svc['key']] = $svc['icon'] ?? null;

            foreach ($svc['models'] ?? [] as $model) {
                $existing[$svc['key'] . '/' . $model['key']] = true;
            }
        }

        $entries = [];
        foreach ($this->readImport() as $importSvc) {
            foreach ($importSvc['models'] ?? [] as $model) {
                if (RetiredModelPolicy::isRetiredCard($model)) {
                    continue;
                }

                $id = $importSvc['key'] . '/' . $model['key'];

                $entries[] = [
                    'id' => $id,
                    'service' => $importSvc['key'],
                    'service_name' => $importSvc['name']
                        ?? $names[$importSvc['key']]
                        ?? $importSvc['key'],
                    'key' => $model['key'],
                    'type' => $model['type'] ?? null,
                    'name' => $model['name'] ?? $model['key'],
                    'description' => $model['description'] ?? null,
                    // The same order the rest of the app picks a model's
                    // icon in: its own, its provider's, its service's.
                    'icon' => $model['icon']
                        ?? $model['provider']['icon']
                        ?? $importSvc['icon']
                        ?? $icons[$importSvc['key']]
                        ?? null,
                    'imported' => isset($existing[$id]),
                    'available' => true,
                    'requires' => null,
                ];
            }
        }

        $keys = $this->modelKeys($directory);

        foreach ($this->readServers() as $server) {
            $available = $this->resolveServer($directory, $server) !== null;

            foreach ($server['models'] ?? [] as $model) {
                $entries[] = [
                    'id' => $server['key'] . '/' . $model['key'],
                    'service' => $server['key'],
                    'service_name' => $server['name'],
                    'key' => $model['key'],
                    'type' => $model['type'] ?? null,
                    'name' => $model['name'] ?? $model['key'],
                    'description' => $model['description'] ?? null,
                    'icon' => $model['icon']
                        ?? $model['provider']['icon']
                        ?? $server['icon']
                        ?? null,
                    // Custom servers are looked up by model key alone, so a
                    // key anywhere in the registry means it is already here.
                    'imported' => isset($keys[$model['key']]),
                    'available' => $available,
                    'requires' => [
                        'type' => isset($server['integration'])
                            ? 'integration'
                            : 'server',
                        'name' => $server['name'],
                    ],
                ];
            }
        }

        return $entries;
    }

    /**
     * Add the catalogs' models to the registry.
     *
     * Models the registry already has are left as they are -- built-in ones
     * only flagged custom, so the admin can manage them -- which makes this
     * safe to repeat. A server's models go onto that server, and are counted
     * as unavailable while the server is not in the registry.
     *
     * @param null|string[] $ids `service/model` ids to import; null for all
     * @return array{created: int, skipped: int, unavailable: int}
     */
    public function import(?array $ids = null): array
    {
        $result = ['created' => 0, 'skipped' => 0, 'unavailable' => 0];

        $wanted = $ids === null ? null : array_flip($ids);

        $directory = $this->registry['directory'];
        $dirty = false;

        $svcIndex = [];
        foreach ($directory as $idx => $svc) {
            $svcIndex[$svc['key']] = $idx;
        }

        foreach ($this->readImport() as $importSvc) {
            $svcKey = $importSvc['key'];

            foreach ($importSvc['models'] as $importModel) {
                if (
                    $wanted !== null
                    && !isset($wanted[$svcKey . '/' . $importModel['key']])
                ) {
                    continue;
                }

                if (RetiredModelPolicy::isRetiredCard($importModel)) {
                    continue;
                }

                if (!isset($svcIndex[$svcKey])) {
                    $importModel['custom'] = true;
                    $newSvc = $importSvc;
                    // Without the flag, load() drops a service the base
                    // registry does not know on the next request.
                    $newSvc['custom'] = true;
                    $newSvc['models'] = [$importModel];
                    $directory[] = $newSvc;
                    $svcIndex[$svcKey] = count($directory) - 1;
                    $dirty = true;
                    $result['created']++;
                    continue;
                }

                $si = $svcIndex[$svcKey];

                $found = false;
                foreach ($directory[$si]['models'] as $mi => $m) {
                    if ($m['key'] === $importModel['key']) {
                        if (empty($directory[$si]['models'][$mi]['custom'])) {
                            $directory[$si]['models'][$mi]['custom'] = true;
                            $dirty = true;
                        }
                        $found = true;
                        break;
                    }
                }

                if (!$found) {
                    $importModel['custom'] = true;
                    $directory[$si]['models'][] = $importModel;
                    $dirty = true;
                    $result['created']++;
                } else {
                    $result['skipped']++;
                }
            }
        }

        $keys = $this->modelKeys($directory);

        foreach ($this->readServers() as $server) {
            $si = $this->resolveServer($directory, $server);

            foreach ($server['models'] ?? [] as $model) {
                if (
                    $wanted !== null
                    && !isset($wanted[$server['key'] . '/' . $model['key']])
                ) {
                    continue;
                }

                if ($si === null) {
                    $result['unavailable']++;
                    continue;
                }

                if (isset($keys[$model['key']])) {
                    $result['skipped']++;
                    continue;
                }

                // Off until the admin has added a key and chosen to offer it:
                // a model on a server with no credentials would only fail.
                $model['custom'] = true;
                $model['enabled'] = false;

                $directory[$si]['models'] ??= [];
                $directory[$si]['models'][] = $model;
                $keys[$model['key']] = true;
                $dirty = true;
                $result['created']++;
            }
        }

        if ($dirty) {
            $this->registry['directory'] = $directory;
            $this->revision++;
            $this->save();
        }

        return $result;
    }

    /**
     * The OpenAI-compatible servers the catalog offers, each with whether the
     * registry already has it -- by key, or a server at the same address the
     * admin added by hand.
     *
     * Integrations such as Ollama are not listed: they are set up from their
     * own settings page, not created by an import.
     *
     * @return array<int,array{
     *     id: string, name: string, description: ?string, icon: ?string,
     *     server: string, imported: bool
     * }>
     */
    public function importableServers(): array
    {
        $directory = $this->registry['directory'] ?? [];
        $servers = [];

        foreach ($this->readServers() as $server) {
            if (isset($server['integration'])) {
                continue;
            }

            $servers[] = [
                'id' => $server['key'],
                'name' => $server['name'],
                'description' => $server['description'] ?? null,
                'icon' => $server['icon'] ?? null,
                'server' => $server['server'],
                'imported' => $this->resolveServer($directory, $server) !== null,
            ];
        }

        return $servers;
    }

    /**
     * Add the catalog's servers to the registry, without API keys and without
     * models -- those are the admin's and import() to add.
     *
     * @param null|string[] $ids server keys to import; null for all
     * @return array{created: int, skipped: int}
     */
    public function importServers(?array $ids = null): array
    {
        $result = ['created' => 0, 'skipped' => 0];

        $wanted = $ids === null ? null : array_flip($ids);
        $directory = $this->registry['directory'];

        foreach ($this->readServers() as $server) {
            if (
                isset($server['integration'])
                || ($wanted !== null && !isset($wanted[$server['key']]))
            ) {
                continue;
            }

            if ($this->resolveServer($directory, $server) !== null) {
                $result['skipped']++;
                continue;
            }

            // The shape LlmConfigApi gives a server added by hand.
            $directory[] = [
                'key' => $server['key'],
                'name' => $server['name'],
                'icon' => $server['icon'] ?? null,
                'server' => $server['server'],
                'headers' => $server['headers'] ?? [],
                'custom' => true,
                'allowed_custom_types' => ['llm'],
                'models' => [],
            ];

            $result['created']++;
        }

        if ($result['created'] > 0) {
            $this->registry['directory'] = $directory;
            $this->save();
        }

        return $result;
    }

    /** @return array<int,array> the services in import.json */
    private function readImport(): array
    {
        $importPath = $this->root . '/config/registry/import.json';
        if (!file_exists($importPath)) {
            return [];
        }

        $import = json_decode(file_get_contents($importPath), true);

        return $import['directory'] ?? [];
    }

    /** @return array<int,array> the servers in servers.json */
    private function readServers(): array
    {
        $path = $this->root . '/config/registry/servers.json';
        if (!file_exists($path)) {
            return [];
        }

        $servers = json_decode(file_get_contents($path), true);

        return $servers['servers'] ?? [];
    }

    /**
     * Where in the directory a catalog server already lives, if anywhere.
     *
     * Matched on key first. Failing that, an OpenAI-compatible server matches
     * a service at the same address, so a server the admin added by hand --
     * with their API key on it -- is used rather than duplicated.
     */
    private function resolveServer(array $directory, array $server): ?int
    {
        foreach ($directory as $index => $svc) {
            if (($svc['key'] ?? null) === $server['key']) {
                return $index;
            }
        }

        if (isset($server['integration']) || empty($server['server'])) {
            return null;
        }

        $address = $this->normalizeAddress($server['server']);

        foreach ($directory as $index => $svc) {
            if (
                !empty($svc['server'])
                && $this->normalizeAddress($svc['server']) === $address
            ) {
                return $index;
            }
        }

        return null;
    }

    private function normalizeAddress(string $address): string
    {
        return rtrim(strtolower(trim($address)), '/');
    }

    /** @return array<string,true> every model key in the directory */
    private function modelKeys(array $directory): array
    {
        $keys = [];

        foreach ($directory as $svc) {
            foreach ($svc['models'] ?? [] as $model) {
                $keys[$model['key']] = true;
            }
        }

        return $keys;
    }


    public function load(): void
    {
        $this->registry = json_decode(
            file_get_contents($this->root . '/config/registry/base.json'),
            true
        ) ?? [];

        if (file_exists(self::storedPath($this->root))) {
            $registry = $this->readStoredRegistry();

            // Merge here
            $this->registry = $this->merge($this->registry, $registry);
        }

        $this->seedOpenRouterFusionModels();
        $this->normalizeReasoningProfiles();
        $this->registry['directory'] = RetiredModelPolicy::cleanDirectory($this->registry['directory'] ?? []);
        $this->revision++;
    }

    /** @return array<string,mixed> */
    private function readStoredRegistry(): array
    {
        $path = self::storedPath($this->root);
        try {
            $stored = json_decode(
                (string) file_get_contents($path),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $exception) {
            throw new RuntimeException(
                'The model registry storage is invalid.',
                previous: $exception,
            );
        }
        if (!is_array($stored)) {
            throw new RuntimeException('The model registry storage is invalid.');
        }

        if ($this->secretCipher->isEnvelope($stored)) {
            return $this->secretCipher->decrypt($stored);
        }

        if (
            strtolower(trim($this->environment)) === 'prod'
            && $this->legacyReadMode !== 'enabled'
            && $this->storageGuard->containsSecrets($stored)
        ) {
            throw new RuntimeException(
                'Plaintext model registry secrets are forbidden in production.',
            );
        }

        return $stored;
    }

    private function seedOpenRouterFusionModels(): void
    {
        if (!isset($this->registry['directory']) || !is_array($this->registry['directory'])) {
            return;
        }

        foreach ($this->registry['directory'] as &$service) {
            if (!$this->isOpenRouterCustomService($service)) {
                continue;
            }

            $existing = [];
            foreach ($service['models'] ?? [] as $model) {
                if (isset($model['key'])) {
                    $existing[$model['key']] = true;
                }
            }

            $service['models'] ??= [];

            foreach (self::OPENROUTER_FUSION_MODELS as $model) {
                if (isset($existing[$model['key']])) {
                    continue;
                }

                $service['models'][] = $model;
            }

            $types = $service['allowed_custom_types'] ?? ['llm'];
            $types[] = 'llm';
            $service['allowed_custom_types'] = array_values(array_unique($types));
        }

        unset($service);
    }

    private function isOpenRouterCustomService(array $service): bool
    {
        if (!($service['custom'] ?? false)) {
            return false;
        }

        $name = strtolower((string) ($service['name'] ?? ''));
        $server = strtolower((string) ($service['server'] ?? ''));

        return $name === 'openrouter'
            || str_contains($server, 'openrouter.ai/api');
    }

    private function normalizeReasoningProfiles(): void
    {
        if (!isset($this->registry['directory']) || !is_array($this->registry['directory'])) {
            return;
        }

        foreach ($this->registry['directory'] as &$service) {
            if (!isset($service['models']) || !is_array($service['models'])) {
                continue;
            }

            foreach ($service['models'] as &$model) {
                if (!array_key_exists('reasoning', $model['capabilities'] ?? [])) {
                    continue;
                }

                $profile = ReasoningProfile::normalize($model['capabilities']['reasoning']);
                if ($profile === null) {
                    unset($model['capabilities']['reasoning']);
                    continue;
                }

                $model['capabilities']['reasoning'] = $profile;
            }
            unset($model);
        }
        unset($service);
    }

    private function merge(array $base, array $override): array
    {
        if (!isset($override['directory'])) {
            return $base;
        }

        $map = [];
        foreach ($base['directory'] as $item) {
            $models = [];
            foreach ($item['models'] as $model) {
                $models[$model['key']] = $model;
            }

            $map[$item['key']] = $item;
            $map[$item['key']]['models'] = $models;
        }

        foreach ($override['directory'] as $item) {
            if (!isset($item['key'])) {
                continue;
            }

            $key = $item['key'];
            if (!isset($map[$key])) {
                if (isset($item['custom']) && $item['custom']) {
                    $models = [];
                    foreach ($item['models'] as $model) {
                        $models[$model['key']] = $model;
                    }

                    $map[$key] = $item;
                    $map[$key]['models'] = $models;
                }

                continue;
            }

            foreach (['server', 'api_key', 'headers', 'allowed_custom_types'] as $field) {
                if (array_key_exists($field, $item)) {
                    $map[$key][$field] = $item[$field];
                }
            }

            foreach ($item['models'] as $model) {
                if (!isset($map[$key]['models'][$model['key']])) {
                    if (isset($model['custom']) && $model['custom']) {
                        $map[$key]['models'][$model['key']] = $model;
                    }

                    continue;
                }

                // Override following properties:
                // - name
                // - description
                // - enabled
                if (isset($model['name'])) {
                    $map[$key]['models'][$model['key']]['name'] = $model['name'];
                }

                if (isset($model['description'])) {
                    $map[$key]['models'][$model['key']]['description'] = $model['description'];
                }

                if (isset($model['enabled'])) {
                    $map[$key]['models'][$model['key']]['enabled'] = $model['enabled'];
                }

                // « Bon pour » written by the admin wins over the shipped one, even emptied.
                if (isset($model['use_for'])) {
                    $map[$key]['models'][$model['key']]['use_for'] = $model['use_for'];
                }

                // « En retrait » (exigence 8) : toujours utilisable, plus mis en avant.
                if (isset($model['attributes']['deprecated'])) {
                    $map[$key]['models'][$model['key']]['attributes']['deprecated'] = (bool) $model['attributes']['deprecated'];
                }

                // Les prix relevés chez fal (app:sync:fal-pricing) sont propres à l'installation.
                if (isset($model['fal_pricing']) && is_array($model['fal_pricing'])) {
                    $map[$key]['models'][$model['key']]['fal_pricing'] = $model['fal_pricing'];
                }
            }
        }

        $map = array_values($map);
        foreach ($map as &$item) {
            $item['models'] = array_values($item['models']);
        }

        $base = $this->registry;
        $base['directory'] = $map;
        return $base;
    }
}
