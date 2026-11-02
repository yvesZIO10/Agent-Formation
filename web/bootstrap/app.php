<?php

declare(strict_types=1);

use Easy\Container\Container;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\ServiceProviderInterface;
use Shared\Infrastructure\Performance\PerformanceRecorder;

// Make everything relative to the application root directory.
chdir(dirname(__DIR__));

// Configure class autoloading
require __DIR__ . '/autoload.php';

/** @var Container $container */
$container = require 'container.php';

/** @var (ServiceProviderInterface|string)[] $providers */
$providers = $container->get('providers');

/** @var (BootstrapperInterface|string)[] $bootstrappers */
$bootstrappers = $container->get('bootstrappers');

$app = new Application(
    $container,
    (bool) $container->get('config.enable_debugging'),
    $container->get(PerformanceRecorder::class),
);
$bootstrapStartedAt = hrtime(true);
$app->addServiceProvider(...$providers)
    ->addBootstrapper(...$bootstrappers)
    ->boot();
$container->get(PerformanceRecorder::class)->record(
    'bootstrap.total',
    PerformanceRecorder::elapsedMilliseconds($bootstrapStartedAt),
);

return $container;
