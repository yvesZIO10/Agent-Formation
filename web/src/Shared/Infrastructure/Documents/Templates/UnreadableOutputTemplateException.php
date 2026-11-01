<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

use RuntimeException;
use Throwable;

/**
 * The file cannot be opened as the format it claims to be. Raised at upload,
 * where the person can still replace it, instead of at export time.
 *
 * It carries a reason rather than a bare failure, so the screen can say what
 * is wrong with the file and what to do about it.
 */
class UnreadableOutputTemplateException extends RuntimeException
{
    public function __construct(
        public readonly string $format,
        public readonly UnreadableOutputTemplateReason $reason = UnreadableOutputTemplateReason::DAMAGED,
        /** The format the file actually looks like, when one was recognised. */
        public readonly ?string $detectedFormat = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf(
                'The %s output template could not be read (%s).',
                strtoupper($format),
                $reason->value
            ),
            0,
            $previous
        );
    }
}
