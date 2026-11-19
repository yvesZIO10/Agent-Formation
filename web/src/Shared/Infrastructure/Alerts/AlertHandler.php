<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Alerts;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

/** Every error of the log, kept for the e-mail of the operator: the message and the exception, never the context. */
final class AlertHandler extends AbstractProcessingHandler
{
    public function __construct(private Alerts $alerts)
    {
        parent::__construct(Level::Error);
    }

    protected function write(LogRecord $record): void
    {
        $error = $record->context['exception'] ?? null;
        $this->alerts->add($record->message . ($error instanceof Throwable ? ' (' . $error::class . ' : ' . $error->getMessage() . ')' : ''));
    }
}
