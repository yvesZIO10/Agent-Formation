<?php

declare(strict_types=1);

use Access\Domain\ValueObjects\AccessPolicyMode;
use Dotenv\Dotenv;
use Easy\Container\Container;
use Shared\Infrastructure\Config\Config;
use Shared\Infrastructure\Config\ConfigResolver;
use Shared\Infrastructure\Config\EnvironmentBoolean;
use Shared\Infrastructure\Config\ModelRegistryStorageGuard;
use Shared\Infrastructure\Config\ProviderWebhookConfigurationGuard;
use Shared\Infrastructure\Config\ProviderRemoteAssetConfigurationGuard;
use Shared\Infrastructure\Config\ProductionAccessPolicyGuard;
use Shared\Infrastructure\Config\ProductionConfigurationGuard;
use Shared\Infrastructure\Config\ProductionDatabaseGuard;
use Shared\Infrastructure\Performance\PerformanceRecorder;
use Workspace\Infrastructure\Security\EnvironmentKeyEncryptionKeyProvider;

$rootDir = dirname(__DIR__);

// Load environment variables.
$dotenv = Dotenv::createImmutable(
    $rootDir,
    ['.env', '.env.example']
)->safeLoad();

$environment = (string) env('ENVIRONMENT', 'install');
$enableDebugging = EnvironmentBoolean::read('DEBUG');
$enableCaching = EnvironmentBoolean::read('CACHE');
$providerWebhooksEnabled = EnvironmentBoolean::read(
    'SECURITY_PROVIDER_WEBHOOKS_ENABLED',
);
$providerRemoteAssetsEnabled = EnvironmentBoolean::read(
    'SECURITY_PROVIDER_REMOTE_ASSETS_ENABLED',
);
$lumaSweeperEnabled = EnvironmentBoolean::read(
    'SECURITY_LUMA_TEMP_INPUT_SWEEPER_ENABLED',
);
$modelRegistryLegacyReadEnabled = EnvironmentBoolean::read(
    'MODEL_REGISTRY_LEGACY_READ_ENABLED',
);
$optionSecretLegacyReadEnabled = EnvironmentBoolean::read(
    'OPTION_SECRET_LEGACY_READ_ENABLED',
);
$byokKekKeyringFile = trim((string) env(
    'BYOK_KEK_KEYRING_FILE',
    'var/security/byok-kek-keyring.json',
));
if (
    $byokKekKeyringFile !== ''
    && preg_match('/^(?:[A-Za-z]:[\\\\\/]|[\\\\\/])/', $byokKekKeyringFile) !== 1
) {
    $byokKekKeyringFile = $rootDir . '/' . ltrim(
        str_replace('\\', '/', $byokKekKeyringFile),
        '/',
    );
}

ProviderWebhookConfigurationGuard::assertSafe($providerWebhooksEnabled);
ProviderRemoteAssetConfigurationGuard::assertSafe(
    $providerRemoteAssetsEnabled,
    $lumaSweeperEnabled
);

ProductionConfigurationGuard::assertSafe(
    $environment,
    $enableDebugging,
    $enableCaching,
    (string) env('JWT_TOKEN', ''),
    (string) env('AUDIT_LOG_HMAC_KEYS', '{}'),
    (int) env('AUDIT_LOG_HMAC_CURRENT_VERSION', 0)
);
(new ModelRegistryStorageGuard())->assertSafe(
    $rootDir,
    $environment,
    $modelRegistryLegacyReadEnabled,
);

// Production runs on MySQL; SQLite needs a dated and approved exception,
// traced once a day (US-056).
$databaseGuard = new ProductionDatabaseGuard();
$today = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$sqliteException = $databaseGuard->assertSafe(
    $environment,
    (string) env('DB_DRIVER', ''),
    (string) env('PRODUCTION_SQLITE_EXCEPTION', ''),
    $today,
);
if ($sqliteException !== null) {
    $databaseGuard->trace($sqliteException, $rootDir . '/var/log', $today);
}

// Sharing ignored in production (shadow) is allowed for a rollback, but
// reported once a day.
$accessGuard = new ProductionAccessPolicyGuard();
$accessWarning = $accessGuard->warning($environment, AccessPolicyMode::current());
if ($accessWarning !== null) {
    $accessGuard->trace($accessWarning, $rootDir . '/var/log', $today);
}

// Load configuration.
$config = new Config();

// env(), not $_ENV: under systemd the .env arrives as the process environment and never reaches $_ENV,
// so the Agents' services read and wrote uploads in public/ while the site served public_html (30/09).
$webroot = $rootDir . "/" . trim((string) env('PUBLIC_DIR', 'public'), '/');
$authenticatedHarness = $environment === 'test'
    && (string) env('AVATAWORK_E2E_RELEASE_AUTHENTICATED', '0') === '1';
$runtimeDir = $authenticatedHarness
    ? rtrim((string) env('AVATAWORK_E2E_RUNTIME_ROOT', ''), '/\\')
    : $rootDir . '/var';
if ($authenticatedHarness && ($runtimeDir === '' || !is_dir($runtimeDir))) {
    throw new RuntimeException('The authenticated harness requires an existing isolated runtime directory.');
}
$config->set('dirs', [
    'root' => $rootDir,
    // The authenticated test harness has its own keyring and must not read the developer's encrypted registry.
    'model_registry_root' => $environment === 'test' && (string) env('AVATAWORK_E2E_RELEASE_AUTHENTICATED', '0') === '1'
        ? (string) env('AVATAWORK_E2E_REGISTRY_ROOT', $rootDir) : $rootDir,
    'webroot' => $webroot,
    'cache' => $runtimeDir . '/cache',
    'log' => $runtimeDir . '/log/',
    'watch_workflows' => $runtimeDir . '/watch-workflows',
    'src' => $rootDir . '/src',
    'views' => $rootDir . '/resources/views',
    'uploads' => $authenticatedHarness ? $runtimeDir . '/uploads' : $webroot . '/uploads',
    'private' => $runtimeDir . '/private',
    'private_uploads' => $runtimeDir . '/private/uploads',
    'private_embeddings' => $runtimeDir . '/private/embeddings',
    'locale' => $rootDir . '/locale',
    'extensions' => $rootDir . '/extra/extensions',
    'artifacts' => $rootDir . '/extra/artifacts',
]);
$config->set('environment', $environment);
$config->set("enable_debugging", $enableDebugging);
$config->set('enable_caching', $enableCaching);
$rumEnabled = EnvironmentBoolean::read('PERFORMANCE_RUM_ENABLED', true);
$rumSampleRate = filter_var(
    env('PERFORMANCE_RUM_SAMPLE_RATE', $environment === 'prod' ? 0.10 : 1.0),
    FILTER_VALIDATE_FLOAT,
);
$config->set('performance', [
    'rum_enabled' => $rumEnabled,
    'rum_sample_rate' => max(0.0, min(
        1.0,
        $rumSampleRate === false ? ($environment === 'prod' ? 0.10 : 1.0) : (float) $rumSampleRate,
    )),
    'work_folder_overview_enabled' => EnvironmentBoolean::read(
        'WORK_FOLDER_OVERVIEW_ENABLED',
        true,
    ),
]);
$config->set('security', [
    // Critical integration surfaces remain fail-closed until their dedicated
    // remediation and deployment checks have been completed.
    'provider_remote_assets_enabled' => $providerRemoteAssetsEnabled,
    'luma_temp_input_sweeper_enabled' => $lumaSweeperEnabled,
    'luma_temp_input_sweeper_max_staleness' => (int) env(
        'SECURITY_LUMA_TEMP_INPUT_SWEEPER_MAX_STALENESS',
        7_200
    ),
    'provider_webhooks_enabled' => $providerWebhooksEnabled,
    'provider_metadata_writes_enabled' => EnvironmentBoolean::read(
        'SECURITY_PROVIDER_METADATA_WRITES_ENABLED'
    ),
    'offline_payments_enabled' => EnvironmentBoolean::read(
        'SECURITY_OFFLINE_PAYMENTS_ENABLED'
    ),
    // Derive a purpose-specific, non-reversible key. Raw identifiers are
    // never persisted by the application-level rate limiter.
    'rate_limit_hmac_key' => hash_hmac(
        'sha256',
        'avatawork-rate-limit-v1',
        (string) env('JWT_TOKEN', 'development-rate-limit-key')
    ),
    'csrf_cookie_name' => (string) env('COOKIE_PREFIX', '') . 'csrf',
    'byok_kek_provider_class' => (string) env(
        'BYOK_KEK_PROVIDER_CLASS',
        EnvironmentKeyEncryptionKeyProvider::class
    ),
    'byok_kek_keyring' => (string) env('BYOK_KEK_KEYRING', '{}'),
    'byok_kek_current_version' => (int) env(
        'BYOK_KEK_CURRENT_VERSION',
        0
    ),
    'byok_kek_keyring_file' => $byokKekKeyringFile,
    'byok_kek_local_auto_initialize' => strtolower($environment) !== 'prod'
        && EnvironmentBoolean::read('BYOK_KEK_LOCAL_AUTO_INITIALIZE', true),
    // Plaintext dual-read exists only for the bounded production migration.
    // It is disabled before and immediately after that maintenance window.
    'byok_legacy_read_enabled' => EnvironmentBoolean::read(
        'BYOK_LEGACY_READ_ENABLED'
    ),
    'model_registry_legacy_read_enabled' => $modelRegistryLegacyReadEnabled
        ? 'enabled'
        : 'disabled',
    'option_secret_legacy_read_enabled' => $optionSecretLegacyReadEnabled,
]);

// Off-site copy of the backups (US-081): a bucket distinct from the one of the
// application. The variables are given to the backup command only, never to
// the running application.
$config->set('backup', [
    'driver' => (string) env('BACKUP_S3_BUCKET', '') === '' ? 'local' : 's3',
    's3' => [
        'bucket' => (string) env('BACKUP_S3_BUCKET', ''),
        'region' => (string) env('BACKUP_S3_REGION', ''),
        'endpoint' => (string) env('BACKUP_S3_ENDPOINT', ''),
        'access_key_id' => (string) env('BACKUP_S3_ACCESS_KEY_ID', ''),
        'secret_access_key' => (string) env('BACKUP_S3_SECRET_ACCESS_KEY', ''),
        'path_style' => EnvironmentBoolean::read('BACKUP_S3_USE_PATH_STYLE_ENDPOINT'),
        'server_side_encryption' => (string) env('BACKUP_S3_SERVER_SIDE_ENCRYPTION', ''),
        'insecure_endpoint_allowed' => EnvironmentBoolean::read('BACKUP_S3_INSECURE_ENDPOINT_ALLOWED'),
    ],
]);

$lc = json_decode(file_get_contents($rootDir . '/locale/locale.json'), true);
$config->set('locale', $lc);

// Setup container.
$container = new Container();

$container->pushResolver(new ConfigResolver($config));
$container->set(Config::class, $config);
// Files stay on the local disk before 28/10 (object storage US-070..076
// postponed): the backup command sees an application without a bucket.
$container->set(
    \Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration::class,
    new \Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration(['driver' => 'local'])
);

$container->set('bootstrappers', require 'config/bootstrappers.php');
$container->set('commands', require 'config/commands.php');
$container->set('migrations', require 'config/migrations.php');
$container->set('providers', require 'config/providers.php');

// Get version
$version = file_exists($rootDir . '/VERSION')
    ? file_get_contents($rootDir . '/VERSION')
    : 'dev';
$container->set('version', $version ? trim($version) : 'dev');

$performanceEnabled = EnvironmentBoolean::read(
    'PERFORMANCE_SERVER_ENABLED',
    true,
);
$defaultPerformanceSampleRate = $environment === 'prod' ? 0.10 : 1.0;
$performanceSampleRate = filter_var(
    env('PERFORMANCE_SERVER_SAMPLE_RATE', $defaultPerformanceSampleRate),
    FILTER_VALIDATE_FLOAT,
);
$container->set(
    PerformanceRecorder::class,
    new PerformanceRecorder(
        $performanceEnabled,
        $performanceSampleRate === false
            ? $defaultPerformanceSampleRate
            : (float) $performanceSampleRate,
        $version ? trim($version) : 'dev',
    ),
);

// BUILD_SHA is supplied by the immutable release artifact. Never reflect an
// arbitrary environment value from the public version endpoint.
$buildSha = strtolower(trim((string) env('BUILD_SHA', '')));
$container->set(
    'build.sha',
    preg_match('/\A[0-9a-f]{40,64}\z/', $buildSha) === 1
        ? $buildSha
        : 'unknown'
);

if ($authenticatedHarness && env('AVATAWORK_E2E_DETERMINISTIC_AGENTS') === '1') {
    $container->set(\AgentWork\Infrastructure\OpenAi\AgentsClient::class, require $rootDir . '/scripts/mission-e2e-client.php');
}
return $container;
