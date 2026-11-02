<?php

/**
 * Creates the initial administrator from ADMIN_* environment variables.
 *
 * - ADMIN_EMAIL empty: nothing is done.
 * - Account already exists: it is left untouched (password and role are
 *   never rewritten on restart).
 * - Invalid or weak configuration: exits with status 1 so the container
 *   startup fails instead of running with an unsafe administrator.
 */

declare(strict_types=1);

use Doctrine\ORM\EntityManagerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Application\Services\DefaultAdminConfigurationException;
use User\Application\Services\DefaultAdminProvisioner;
use User\Application\Services\DefaultAdminProvisioningOutcome;
use User\Domain\Repositories\UserRepositoryInterface;

require __DIR__ . '/../bootstrap/autoload.php';

/** @var \Easy\Container\Container $container */
$container = require __DIR__ . '/../bootstrap/app.php';

$email = (string) env('ADMIN_EMAIL', '');

$provisioner = new DefaultAdminProvisioner(
    $container->get(UserRepositoryInterface::class),
    $container->get(Dispatcher::class),
);

try {
    $outcome = $provisioner->provision(
        (string) env('ENVIRONMENT', 'prod'),
        $email,
        env('ADMIN_PASSWORD'),
        env('ADMIN_FIRST_NAME'),
        env('ADMIN_LAST_NAME'),
    );
} catch (DefaultAdminConfigurationException $e) {
    fwrite(STDERR, 'Admin provisioning refused: ' . $e->getMessage() . "\n");
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Admin provisioning failed: ' . $e->getMessage() . "\n");
    exit(1);
}

switch ($outcome) {
    case DefaultAdminProvisioningOutcome::SKIPPED:
        echo "ADMIN_EMAIL is not set: no administrator provisioned.\n";
        break;

    case DefaultAdminProvisioningOutcome::ALREADY_EXISTS:
        echo "Account {$email} already exists: left unchanged.\n";
        break;

    case DefaultAdminProvisioningOutcome::CREATED:
        /** @var EntityManagerInterface $em */
        $em = $container->get(EntityManagerInterface::class);
        $em->flush();
        echo "Administrator {$email} created.\n";
        break;
}
