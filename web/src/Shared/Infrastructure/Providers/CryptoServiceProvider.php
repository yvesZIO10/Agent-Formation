<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Providers;

use Application;
use Override;
use Shared\Infrastructure\Crypto\EncrypterInterface;
use Shared\Infrastructure\Crypto\KeyProvider;
use Shared\Infrastructure\Crypto\OpenSslEncrypter;
use Shared\Infrastructure\ServiceProviderInterface;

/**
 * Binds the encryption layer.
 *
 * Registered early, and deliberately without touching the key: a missing
 * APP_ENCRYPTION_KEY must not stop the application from booting. It surfaces
 * when something actually tries to store a secret, via
 * {@see EncrypterInterface::isAvailable()} or a thrown
 * MissingEncryptionKeyException -- so an installation with no connectors
 * configured never notices, and one that needs it gets a precise message.
 */
class CryptoServiceProvider implements ServiceProviderInterface
{
    #[Override]
    public function register(Application $app): void
    {
        $keys = new KeyProvider();

        $app->set(KeyProvider::class, $keys);
        $app->set(EncrypterInterface::class, new OpenSslEncrypter($keys));
    }
}
