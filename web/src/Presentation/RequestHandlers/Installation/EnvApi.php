<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Installation;

use Dotenv\Dotenv;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Menv\Env;
use Easy\Router\Attributes\Route;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Crypto\KeyProvider;
use Throwable;
use Workspace\Infrastructure\Security\EnvironmentKeyEncryptionKeyProvider;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

#[Route(path: '/env', method: RequestMethod::POST)]
class EnvApi extends InstallationApi implements
    RequestHandlerInterface
{
    public function __construct(
        #[Inject('config.dirs.root')]
        private string $rootDir,
        private EnvironmentKeyEncryptionKeyProvider $kek,
        #[Inject('config.security.byok_kek_provider_class')]
        private string $kekProviderClass = EnvironmentKeyEncryptionKeyProvider::class,
        private SafeFileRemover $files,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $this->setupEnvironment($request->getParsedBody());
        } catch (Throwable $th) {
            $this->files->removeFile($this->rootDir . '/.env', FileRemovalPurpose::INSTALLER);

            throw $th;
        }

        return new EmptyResponse();
    }

    private function setupEnvironment(object $payload)
    {
        // Save env file
        $path = $this->rootDir . '/.env';
        if (!file_exists($path)) {
            // Create a new .env file
            copy($this->rootDir . '/.env.example', $path);
        }

        $menv = new Env($path);
        $menv
            ->set('ENVIRONMENT', 'install') // Will be updated to 'production' after installation
            ->set('DEBUG', true) // Will be updated to false after installation
            ->set('JWT_TOKEN', bin2hex(random_bytes(16)))
            ->set('APP_ENCRYPTION_KEY', KeyProvider::generate())
            ->set('DB_DRIVER', 'mysql')
            ->set('DB_USER', $payload->db->user)
            ->set('DB_PASSWORD', $payload->db->password)
            ->set('DB_HOST', $payload->db->host)
            ->set('DB_PORT', $payload->db->port)
            ->set('DB_NAME', $payload->db->name);

        // Production refuses to start without these, and the installer is
        // the only step every new server goes through. Existing values are
        // kept: replacing them would orphan signed logs and encrypted secrets.
        $current = Dotenv::parse((string) file_get_contents($path));

        $audit = json_decode((string) ($current['AUDIT_LOG_HMAC_KEYS'] ?? ''), true);
        if (!is_array($audit) || $audit === []) {
            $menv
                ->set('AUDIT_LOG_HMAC_KEYS', json_encode([1 => base64_encode(random_bytes(32))]))
                ->set('AUDIT_LOG_HMAC_CURRENT_VERSION', 1);
        }

        if (
            $this->kekProviderClass === EnvironmentKeyEncryptionKeyProvider::class
            && (int) ($current['BYOK_KEK_CURRENT_VERSION'] ?? 0) < 1
        ) {
            try {
                // Outside prod the provider creates var/security/byok-kek-keyring.json
                // (or reads the one already there) and reports its version;
                // prod only trusts the version written here.
                $menv->set('BYOK_KEK_CURRENT_VERSION', $this->kek->currentVersion());
            } catch (Throwable) {
                // Keyring given another way (BYOK_KEK_KEYRING, disabled
                // auto-initialisation): leave it to the operator.
            }
        }

        $menv->save();
    }
}
