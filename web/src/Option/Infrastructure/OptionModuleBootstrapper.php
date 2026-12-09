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
    private const VERIFY_TTL_SECONDS = 60;

    public function __construct(
        private Application $app,
        private Container $container,
        private OptionResolver $resolver,
        #[Inject('config.environment')]
        private string $environment = 'prod',
    ) {
    }

    public static function invalidateVerificationCache(): void
    {
        if (function_exists('apcu_delete')) {
            @apcu_delete(self::cacheKey());
        }
        $file = self::markerFile();
        if (is_file($file)) {
            @unlink($file);
        }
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

        // Liveness probe never touches the database or decrypts option envelopes.
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        if ($uri === '/health/live' || str_starts_with($uri, '/health/live?')) {
            return;
        }

        if (strtolower($this->environment) === 'prod' && !$this->isRecentlyVerified()) {
            // Force a complete authenticated decode during production boot (cached 60s across workers).
            // Tampered envelopes and forbidden legacy plaintext fail before a request can consume credentials.
            try {
                $this->resolver->verifyStorage();
                $this->markVerified();
            } catch (TableNotFoundException) {
                // Fresh database: the option storage does not exist yet, so
                // there is nothing to verify. The migrations run by this very
                // boot (bin/console migrations:migrate) create it.
            }
        }

        $this->applyAdminSettings();
    }

    private function isRecentlyVerified(): bool
    {
        if (function_exists('apcu_fetch')) {
            $ok = false;
            $val = @apcu_fetch(self::cacheKey(), $ok);
            if ($ok && $val === true) {
                return true;
            }
        }
        $file = self::markerFile();
        if (!is_file($file)) {
            return false;
        }
        $mtime = @filemtime($file);

        return $mtime !== false && (time() - $mtime) < self::VERIFY_TTL_SECONDS;
    }

    private function markVerified(): void
    {
        if (function_exists('apcu_store')) {
            @apcu_store(self::cacheKey(), true, self::VERIFY_TTL_SECONDS);
        }
        @file_put_contents(self::markerFile(), (string) time());
    }

    private static function cacheKey(): string
    {
        return 'demobox_opt_verified_' . substr(sha1(__DIR__), 0, 10);
    }

    private static function markerFile(): string
    {
        return sys_get_temp_dir() . '/' . self::cacheKey();
    }

    /**
     * Settings the admin now owns, each still readable from .env as a
     * fallback until every server is migrated. An admin value wins: it is
     * put where every existing env() reader already looks.
     */
    private const ADMIN_SETTINGS = [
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
