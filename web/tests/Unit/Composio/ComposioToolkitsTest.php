<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use Composio\Application\ComposioToolkits;
use PHPUnit\Framework\TestCase;

final class ComposioToolkitsTest extends TestCase
{
    public function testNothingIsOpenUntilAnAdministratorOpensIt(): void
    {
        $this->assertSame([], (new ComposioToolkits())->available());
        $this->assertSame([], (new ComposioToolkits([]))->available());
        $this->assertFalse((new ComposioToolkits())->isAvailable('gmail'));
    }

    /** A toolkit listed without a mode is not implicitly open. */
    public function testAToolkitWithoutAModeStaysClosed(): void
    {
        $toolkits = new ComposioToolkits(['gmail' => [], 'github' => ['mode' => 'read']]);

        $this->assertSame(['github'], $toolkits->available());
        $this->assertFalse($toolkits->isAvailable('gmail'));
    }

    public function testAnExplicitlyDisabledToolkitIsExcluded(): void
    {
        $toolkits = new ComposioToolkits([
            'gmail' => ['mode' => 'off'],
            'slack' => ['mode' => 'write'],
        ]);

        $this->assertSame(['slack'], $toolkits->available());
    }

    public function testSlugsAreNormalizedAndRubbishIsDropped(): void
    {
        $toolkits = new ComposioToolkits([
            ' GMail ' => ['mode' => 'read'],
            'drop table' => ['mode' => 'read'],
        ]);

        $this->assertSame(['gmail'], $toolkits->available());
        $this->assertTrue($toolkits->isAvailable('GMAIL'));
    }

    public function testLabelsAreDerivedRatherThanMaintained(): void
    {
        $toolkits = new ComposioToolkits(['google_drive' => ['mode' => 'read']]);

        $this->assertSame('Google Drive', $toolkits->label('google_drive'));
    }
}
