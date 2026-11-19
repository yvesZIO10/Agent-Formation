<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Providers;

use Application;
use Easy\Container\Attributes\Inject;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Formatter\JsonFormatter;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\Alerts\AlertHandler;
use Shared\Infrastructure\Alerts\Alerts;
use Shared\Infrastructure\ServiceProviderInterface;
use Shared\Infrastructure\Performance\PerformanceRecorder;

class LoggerServiceProvider implements ServiceProviderInterface
{
    /**
     * @param string $logDir
     * @return void
     */
    public function __construct(
        #[Inject('config.dirs.log')]
        private string $logDir,
        private PerformanceRecorder $performance,
    ) {
    }

    /** @inheritDoc */
    public function register(Application $app): void
    {
        $maxFiles = max(1, (int) env('LOG_MAX_FILES', 14));
        $errorMaxFiles = max(1, (int) env('LOG_ERROR_MAX_FILES', 30));

        $logger = new Logger('app');

        $logger->pushHandler(new RotatingFileHandler(
            $this->logDir . '/app.log',
            $maxFiles,
            Level::Debug,
        ));

        $logger->pushHandler(new RotatingFileHandler(
            $this->logDir . '/error.log',
            $errorMaxFiles,
            Level::Error,
            bubble: false,
        ));

        // Pushed last, it runs first: every error also waits for the e-mail of the operator (SendAlerts).
        $logger->pushHandler(new AlertHandler(new Alerts($this->logDir)));

        $logger->pushProcessor(new PsrLogMessageProcessor());

        $performanceHandler = new RotatingFileHandler(
            $this->logDir . '/performance.log',
            $maxFiles,
            Level::Info,
        );
        $performanceHandler->setFormatter(new JsonFormatter(
            JsonFormatter::BATCH_MODE_JSON,
            true,
        ));
        $performanceLogger = new Logger('performance');
        $performanceLogger->pushHandler($performanceHandler);
        $this->performance->attachLogger($performanceLogger);

        $app->set(LoggerInterface::class, $logger);
    }
}
