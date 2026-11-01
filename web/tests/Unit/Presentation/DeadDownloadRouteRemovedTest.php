<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

/**
 * Audit C2-32 : /app/download/{id}/{time}/{jeton} ne contrôlait pas le
 * propriétaire. Aucun code ne fabriquait ces liens : la route est retirée.
 */
final class DeadDownloadRouteRemovedTest extends TestCase
{
    public function testTheUnusedSignedDownloadRouteIsGone(): void
    {
        self::assertFalse(class_exists('Presentation\RequestHandlers\App\DownloadRequestHandler'));
    }
}
