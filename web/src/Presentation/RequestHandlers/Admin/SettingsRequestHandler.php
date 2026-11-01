<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Composio\Infrastructure\Http\ComposioToolkitDirectory;
use Ai\Domain\Embedding\VectorStoreInterface;
use Billing\Infrastructure\Currency\RateProviderCollectionInterface;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Billing\Infrastructure\Tax\TaxEngineInterface;
use Composio\Domain\Repositories\ComposioExecutionRepositoryInterface;
use DateTimeImmutable;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\CurrencyResource;
use Preset\Infrastructure\Services\SeedImporter;
use Presentation\Response\ViewResponse;
use Presentation\Security\ModelRegistrySecretPolicy;
use Progression\Application\Services\CoachRuntimeAssistantResolver;
use Progression\Application\Services\CoachReadinessMetrics;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\CurrencyCode;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use Shared\Infrastructure\FileSystem\CdnAdapterCollectionInterface;
use Shared\Infrastructure\Helpers\LocaleAssetHelper;
use Shared\Infrastructure\I18n\LocaleSettings;
use Shared\Infrastructure\Services\ModelRegistry;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Intl\Exception\MissingResourceException;

#[Route(path: '/settings', method: RequestMethod::GET)]
#[Route(path: '/settings/web-research', method: RequestMethod::GET)]
#[Route(
    path: '/settings/[general|models|logo|billing|payments|credits|provider-balances|rate-providers|affiliates|tax-engines|openai|cohere|anthropic|xai|ollama|elevenlabs|speechify|falai|luma|stabilityai|gcp|azure|clipdrop|onesignal|serper|searchapi|web-research|composio|mail|smtp|policies|accounts|public-details|recaptcha|appearance|pwa|storage|cdn|embeddings|vector-databases|seeds|languages:name]?',
    method: RequestMethod::GET
)]
#[Route(
    path: '/settings/[identity-providers:group]/[google|linkedin|facebook|github:name]?',
    method: RequestMethod::GET
)]
#[Route(
    path: '/settings/[script-tags:group]/[google-analytics|google-tag-manager|intercom|custom:name]?',
    method: RequestMethod::GET
)]
#[Route(
    path: '/settings/[features:group]/[writer|chat|brainstorm|coach|voiceover'
        . '|video|imagine|visual-studio|composer|community|privacy-safety|rest-api|utilities:name]?',
    method: RequestMethod::GET
)]
class SettingsRequestHandler extends AbstractAdminViewRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private PaymentGatewayFactoryInterface $factory,
        private CdnAdapterCollectionInterface $cdnAdapters,
        private RateProviderCollectionInterface $rateProviders,
        private ServiceCollectionInterface $serviceCollection,
        private ModelRegistry $registry,
        private ModelRegistrySecretPolicy $modelRegistrySecretPolicy,
        private SeedImporter $seeds,
        private LocaleSettings $localeSettings,
        private LocaleAssetHelper $localeAssets,
        #[Inject('config.dirs.webroot')]
        private string $webroot,
        #[Inject('option.credit_rate')]
        private array $rates = [],
        #[Inject('option.composio.toolkits')]
        private ?array $composioToolkits = null,
        #[Inject('option.composio.actions')]
        private ?array $composioActionOverrides = null,
        private ?ComposioExecutionRepositoryInterface $composioExecutions = null,
        private ?CoachReadinessMetrics $coachReadinessMetrics = null,
        private ?CoachRuntimeAssistantResolver $coachRuntimeAssistantResolver = null,
        private ?ComposioToolkitDirectory $composioDirectory = null,
    ) {
    }

    /**
     * @throws MissingResourceException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $name = $request->getAttribute('name');
        $group = $request->getAttribute('group');

        if (!$name && str_ends_with($request->getUri()->getPath(), '/settings/web-research')) {
            $name = 'web-research';
        }

        if (!$name) {
            $name = 'index';
        }

        if ($group) {
            $name = $group . '/' . $name;
        }

        $data = [];
        $currencies = array_filter(
            Currencies::getNames(),
            fn($code) => CurrencyCode::tryFrom($code) !== null,
            ARRAY_FILTER_USE_KEY
        );

        $data['currencies'] = array_map(
            fn($code) => new CurrencyResource($code),
            array_keys($currencies)
        );

        // What applies when an admin field is left empty (t03, lot 3).
        $data['server_settings'] = [
            'retention_version' => (string) env('PRIVACY_RETENTION_POLICY_VERSION', ''),
        ];

        $data['payment_gateways'] = $this->factory;
        $data['cdn_adapters'] = $this->cdnAdapters;
        $data['rate_providers'] = $this->rateProviders;
        $data['vector_stores'] = $this->serviceCollection
            ->ofType(VectorStoreInterface::class);
        $data['tax_engines'] = $this->serviceCollection
            ->ofType(TaxEngineInterface::class);

        $path = $this->webroot . '/app.webmanifest';
        $data['pwa'] = json_decode(
            file_exists($path) ? file_get_contents($path) : '{}'
        );

        if ($name === 'models') {
            $data['services'] = $this->getServices($request);
        }

        if ($name === 'ollama') {
            foreach ($this->registry['directory'] as $service) {
                if (($service['key'] ?? null) !== 'ollama') {
                    continue;
                }

                $data['llm'] = $this->modelRegistrySecretPolicy
                    ->maskService($service);
                break;
            }
        }

        if ($name === 'composio') {
            $data['toolkit_rows'] = $this->composioRows(
                $this->composioToolkits,
                'mode',
            );
            $data['action_rows'] = $this->composioRows(
                $this->composioActionOverrides,
                'kind',
            );
            $data['composio_activity'] = $this->composioActivity();
        }

        if ($name === 'features/coach' && $this->coachReadinessMetrics instanceof CoachReadinessMetrics) {
            $data['coach_readiness'] = $this->coachReadinessMetrics->snapshot();
        }

        if ($name === 'features/coach' && $this->coachRuntimeAssistantResolver instanceof CoachRuntimeAssistantResolver) {
            $data['coach_runtime'] = $this->coachRuntimeAssistantResolver->diagnostics();
        }

        // Read straight into the view: the page is server-rendered, so making
        // it arrive empty and then fetch its own contents would only buy a
        // loading state nobody asked for.
        if ($name === 'seeds') {
            $data['seeds'] = $this->seeds->sets();
        }

        if ($name === 'languages') {
            $data['languages'] = $this->languages();
            $data['language_default'] = $this->localeSettings->default();
            $data['language_source'] = LocaleSettings::SOURCE;
        }

        return new ViewResponse(
            '/templates/admin/settings/' . $name . '.twig',
            $data
        );
    }

    /**
     * What the connected tools have actually been doing.
     *
     * The daily ceiling was set blind: every action was recorded and nothing
     * ever read it back, so an operator picking a number had no measurement
     * to pick it from, and a failing toolkit stayed invisible.
     *
     * @return null|array{
     *     today:array{total:int,failed:int,workspaces:int},
     *     recent:list<array<string,mixed>>
     * }
     */
    private function composioActivity(): ?array
    {
        if ($this->composioExecutions === null) {
            return null;
        }

        $midnight = new DateTimeImmutable('today midnight');

        $recent = [];
        foreach ($this->composioExecutions->recent(20) as $execution) {
            $user = $execution->getUser();

            $recent[] = [
                'at' => $execution->getCreatedAt(),
                // These value objects carry a readonly `value` and no
                // __toString: casting them raises, and the cast only ran once
                // a real action had been recorded.
                'workspace' => $execution->getWorkspace()->getName()->value,
                // Null once the person has been erased: the count stays, the
                // name does not, which is the point of the erasure.
                'user' => $user?->getEmail()?->value,
                'toolkit' => $execution->getToolkit(),
                'action' => $execution->getAction(),
                'succeeded' => $execution->hasSucceeded(),
                'duration' => $execution->getDurationMs(),
            ];
        }

        return [
            'today' => $this->composioExecutions->summarySince($midnight),
            'recent' => $recent,
        ];
    }

    /**
     * The stored map, flattened into the rows the screen edits.
     *
     * A map keyed by slug is what the rest of the code reads; a list of rows
     * is what a person adds to and removes from. The screen writes the map
     * back through the field names, so this is the only place the two shapes
     * meet.
     *
     * @param null|array<string,mixed> $stored
     * @return list<array{slug:string,mode?:string,kind?:string,auth_config_id?:string}>
     */
    private function composioRows(?array $stored, string $field): array
    {
        $rows = [];

        foreach ($stored ?? [] as $slug => $value) {
            $slug = trim((string) $slug);
            if ($slug === '') {
                continue;
            }

            $mode = is_array($value) ? ($value['mode'] ?? null) : $value;

            $row = [
                'slug' => $slug,
                $field => is_string($mode) && trim($mode) !== ''
                    ? strtolower(trim($mode))
                    : 'read',
            ];

            // Composio identifie ce qu'on autorise par une configuration
            // d'authentification, pas par le nom de la boite : sans elle,
            // aucune autorisation ne peut etre ouverte.
            if ($field === 'mode') {
                $authConfig = is_array($value) ? ($value['auth_config_id'] ?? null) : null;
                $row['auth_config_id'] = is_string($authConfig) ? trim($authConfig) : '';
                // Name and logo kept from the catalogue, so the list reads like one.
                // A toolkit opened before the catalogue borrows them from its
                // description (cached a day, never throws); the next save keeps them.
                $text = static fn (string $field): string => is_array($value) && is_string($value[$field] ?? null) ? trim($value[$field]) : '';
                $name = $text('name');
                $description = $text('description');
                $category = $text('category');
                $logo = is_array($value) ? ComposioToolkitDirectory::acceptedLogo($value['logo'] ?? null) : null;
                if (($name === '' || $logo === null || $description === '') && $this->composioDirectory !== null) {
                    $described = $this->composioDirectory->describe($slug);
                    $name = $name !== '' ? $name : $described['name'];
                    $logo ??= $described['logo'];
                    $description = $description !== '' ? $description : $described['description'];
                    $category = $category !== '' ? $category : (string) $described['category'];
                }
                $row['name'] = $name;
                $row['logo'] = $logo ?? '';
                $row['description'] = mb_substr($description, 0, 240);
                $row['category'] = mb_substr($category, 0, 60);
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The catalogue, each language carrying whether it is on and how much of
     * the interface it covers.
     *
     * `complete` is counted rather than derived from the percentage: the two
     * disagree for a language that is a few strings short.
     *
     * @return array<int,array<string,mixed>>
     */
    private function languages(): array
    {
        $stats = $this->localeAssets->stats();
        $languages = [];

        foreach ($this->localeSettings->all() as $locale) {
            $figures = $stats[$locale['code']] ?? null;

            $languages[] = [
                ...$locale,
                // Null, not zero: nobody has measured it yet, which is a
                // different thing from nothing being translated.
                // Two decimals, rounded down: three thousand strings mean a
                // whole percent is thirty of them, and rounding up would let a
                // language a few short of finished read as a hundred percent.
                'progress' => $figures && $figures['total'] > 0
                    ? floor(10000 * $figures['translated'] / $figures['total']) / 100
                    : null,
                'complete' => $figures
                    && $figures['total'] > 0
                    && $figures['translated'] >= $figures['total'],
            ];
        }

        return $languages;
    }

    private function getServices(ServerRequestInterface $request): array
    {
        $services = [];
        foreach ($this->registry['directory'] as $service) {
            $service = $this->modelRegistrySecretPolicy->maskService($service);
            $service = $this->normalizeCustomModelTypes($service);
            $models = $service['models'];

            array_walk(
                $models,
                function (&$model) {
                    if (isset($model['rates'])) {
                        array_walk($model['rates'], function (&$rate) {
                            $rate['value'] = $this->rates[$rate['key']] ?? 0;
                        });
                    }
                }
            );
            $models = array_values($models);

            $service['models'] = $models;
            if (isset($service['rates'])) {
                array_walk($service['rates'], function (&$rate) {
                    $rate['value'] = $this->rates[$rate['key']] ?? 0;
                });
            }

            $services[] = $service;
        }

        return $services;
    }

    private function normalizeCustomModelTypes(array $service): array
    {
        if (!($service['custom'] ?? false)) {
            return $service;
        }

        $types = $service['allowed_custom_types'] ?? [];
        if (!in_array('llm', $types, true)) {
            return $service;
        }

        $types[] = 'rerank';
        $service['allowed_custom_types'] = array_values(array_unique($types));

        return $service;
    }
}
