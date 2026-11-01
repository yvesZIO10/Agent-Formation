<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\App\CoachView;

final class CoachViewTest extends TestCase
{
    public function testDisabledCoachRedirectsWithoutResolvingWorkspaceAccess(): void
    {
        $response = (new CoachView(false))->handle(new ServerRequest());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/app', $response->getHeaderLine('Location'));
    }
}
