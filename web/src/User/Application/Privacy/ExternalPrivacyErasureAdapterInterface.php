<?php

declare(strict_types=1);

namespace User\Application\Privacy;

/**
 * Integration contract for subprocessors, backup catalogues and log stores.
 * No implementation is assumed: production activation requires D-04 evidence.
 */
interface ExternalPrivacyErasureAdapterInterface
{
    public function systemKey(): string;

    public function isReady(): bool;

    public function erase(string $subjectReference): void;
}
