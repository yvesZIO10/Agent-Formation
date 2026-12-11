<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Easy\Container\Container;
use Shared\Infrastructure\Config\Config;
use Shared\Infrastructure\Config\ConfigResolver;
use Shared\Infrastructure\Config\EnvironmentBoolean;
use Shared\Infrastructure\Config\ProviderWebhookConfigurationGuard;
use Shared\Infrastructure\Config\ProductionConfigurationGuard;
use Shared\Infrastructure\Performance\PerformanceRecorder;
use Workspace\Infrastructure\Security\EnvironmentKeyEncryptionKeyProvider;

$rootDir = dirname(__DIR__);

// Load environment variables.
$dotenv = Dotenv::createImmutable(
    $rootDir,
    ['.env', '.env.example']
)->safeLoad();

$environment = (string) env('ENVIRONMENT', 'prod');
$enableDebugging = EnvironmentBoolean::read('DEBUG');
$enableCaching = EnvironmentBoolean::read('CACHE');
$providerWebhooksEnabled = EnvironmentBoolean::read(
    'SECURITY_PROVIDER_WEBHOOKS_ENABLED',
);
$optionSecretLegacyReadEnabled = EnvironmentBoolean::read(
    'OPTION_SECRET_LEGACY_READ_ENABLED',
);
$byokKekKeyringFile = trim((string) env(
    'OPTION_KEK_KEYRING_FILE',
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
ProductionConfigurationGuard::assertSafe(
    $environment,
    $enableDebugging,
    $enableCaching,
    (string) env('JWT_TOKEN', ''),
    (string) env('AUDIT_LOG_HMAC_KEYS', '{}'),
    (int) env('AUDIT_LOG_HMAC_CURRENT_VERSION', 0)
);
ProductionConfigurationGuard::assertSideServiceSecrets($environment, (string) env('JWT_TOKEN', ''), [
    'DEMO_BROWSER_SECRET' => (string) env('DEMO_BROWSER_SECRET', ''),
    'WEBINAR_RELAY_SECRET' => (string) env('WEBINAR_RELAY_SECRET', ''),
]);
// Load configuration.
$config = new Config();

// env(), not $_ENV: under systemd the .env arrives as the process environment and never reaches $_ENV,
// so the Agents' services read and wrote uploads in public/ while the site served public_html (30/09).
$webroot = $rootDir . "/" . trim((string) env('PUBLIC_DIR', 'public'), '/');
$runtimeDir = $rootDir . '/var';
$config->set('dirs', [
    'root' => $rootDir,
    'webroot' => $webroot,
    'cache' => $runtimeDir . '/cache',
    'log' => $runtimeDir . '/log/',
    'src' => $rootDir . '/src',
    'views' => $rootDir . '/resources/views',
    'uploads' => $webroot . '/uploads',
    'private' => $runtimeDir . '/private',
    'private_uploads' => $runtimeDir . '/private/uploads',
    'locale' => $rootDir . '/locale',
]);
$config->set('environment', $environment);
$config->set("enable_debugging", $enableDebugging);
$config->set('enable_caching', $enableCaching);
$config->set('security', [
    'provider_webhooks_enabled' => $providerWebhooksEnabled,
    // Derive a purpose-specific, non-reversible key. Raw identifiers are
    // never persisted by the application-level rate limiter.
    'rate_limit_hmac_key' => hash_hmac(
        'sha256',
        'agent-formation-rate-limit-v1',
        (string) env('JWT_TOKEN', 'development-rate-limit-key')
    ),
    'csrf_cookie_name' => (string) env('COOKIE_PREFIX', '') . 'csrf',
    'byok_kek_provider_class' => (string) env(
        'OPTION_KEK_PROVIDER_CLASS',
        EnvironmentKeyEncryptionKeyProvider::class
    ),
    'byok_kek_keyring' => (string) env('OPTION_KEK_KEYRING', '{}'),
    'byok_kek_current_version' => (int) env(
        'OPTION_KEK_CURRENT_VERSION',
        0
    ),
    'byok_kek_keyring_file' => $byokKekKeyringFile,
    'byok_kek_local_auto_initialize' => strtolower($environment) !== 'prod'
        && EnvironmentBoolean::read('OPTION_KEK_LOCAL_AUTO_INITIALIZE', true),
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

return $container;
