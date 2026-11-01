<?php

declare(strict_types=1);

namespace Option\Infrastructure;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Application;
use Easy\Container\Container;
use Easy\Container\Attributes\Inject;
use Option\Domain\Repositories\OptionRepositoryInterface;
use Option\Infrastructure\Repositories\DoctrineOrm\OptionRepository;
use Override;
use Shared\Infrastructure\BootstrapperInterface;

class OptionModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app,
        private Container $container,
        private OptionResolver $resolver,
        #[Inject('config.environment')]
        private string $environment = 'install',
    ) {
    }

    #[Override]
    public function bootstrap(): void
    {
        // Register repository implementations
        $this->app->set(
            OptionRepositoryInterface::class,
            OptionRepository::class
        );

        // Register resolver after its repository binding exists.
        $this->container->pushResolver($this->resolver);

        if (strtolower($this->environment) === 'prod') {
            // Force a complete authenticated decode during production boot.
            // Tampered envelopes and forbidden legacy plaintext then fail
            // before a request can consume integration credentials.
            try {
                $this->resolver->verifyStorage();
            } catch (TableNotFoundException) {
                // Fresh database: the option storage does not exist yet, so
                // there is nothing to verify. The migrations run by this very
                // boot (bin/console migrations:migrate) create it.
            }
        }

        $this->applyAdminSettings();
    }

    /**
     * Settings the admin now owns, each still readable from .env as a
     * fallback until every server is migrated. An admin value wins: it is
     * put where every existing env() reader already looks.
     */
    private const ADMIN_SETTINGS = [
        'option.knowledge.min_score' => 'PINECONE_MIN_SCORE',
        'option.knowledge.internal_models' => 'INTERNAL_KNOWLEDGE_MODELS',
        'option.sharepoint.max_queue_workspace' => 'MICROSOFT_GRAPH_IMPORT_MAX_QUEUE_WORKSPACE',
        'option.sharepoint.max_queue_tenant' => 'MICROSOFT_GRAPH_IMPORT_MAX_QUEUE_TENANT',
        'option.sharepoint.pilot_workspace_ids' => 'SHAREPOINT_TEMPORAL_PILOT_WORKSPACE_IDS',
        'option.policies.retention_version' => 'PRIVACY_RETENTION_POLICY_VERSION',
    ];

    private function applyAdminSettings(): void
    {
        foreach (self::ADMIN_SETTINGS as $option => $name) {
            try {
                $value = $this->resolver->resolve($option);
            } catch (\Throwable) {
                return; // No option table yet (installation): .env only.
            }
            if (is_array($value)) {
                $value = implode(',', array_filter(array_map('trim', array_map('strval', $value)), 'strlen'));
            }
            if ($value === null || $value === '') {
                continue;
            }
            $_ENV[$name] = (string) $value;
        }
    }
}
