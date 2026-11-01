<?php

declare(strict_types=1);

namespace Tests\Unit\VisualStudio;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\VisualStudioSharedProjectRequestHandler;
use Tests\Support\Fixtures;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;

/**
 * Le lien public d'un canva : bon jeton et projet vivant, sinon rien.
 */
final class VisualStudioSharedProjectRequestHandlerTest extends TestCase
{
    private function project(bool $enabled = true, string $token = 'public-token'): VisualStudioProjectEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = new VisualStudioProjectEntity($workspace, $user, 'Campagne printemps', [
            'nodes' => [['id' => 'n1', 'type' => 'prompt', 'position' => ['x' => 0, 'y' => 0], 'data' => ['prompt' => 'Un visuel']]],
            'edges' => [],
        ]);
        $project->setMetadata(['read_only_share' => ['enabled' => $enabled, 'token' => $token]]);

        return $project;
    }

    private function handle(VisualStudioProjectEntity $project, string $token, array $query = ['format' => 'json'])
    {
        $projects = $this->createMock(VisualStudioProjectRepositoryInterface::class);
        $projects->method('ofId')->willReturn($project);

        $request = (new ServerRequest())
            ->withAttribute('id', (string) $project->getId())
            ->withAttribute('token', $token)
            ->withQueryParams($query);

        return (new VisualStudioSharedProjectRequestHandler($projects))->handle($request);
    }

    public function testAValidLinkServesThePublicProjection(): void
    {
        $response = $this->handle($this->project(), 'public-token');
        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Campagne printemps', $payload['title']);
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('noindex, nofollow', $response->getHeaderLine('X-Robots-Tag'));
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
    }

    public function testAWrongOrRevokedTokenIsNotFound(): void
    {
        self::assertSame(404, $this->handle($this->project(), 'other-token')->getStatusCode());
        self::assertSame(404, $this->handle($this->project(enabled: false), 'public-token')->getStatusCode());
    }

    public function testATrashedOrArchivedProjectIsNoLongerShared(): void
    {
        [$user] = Fixtures::userAndWorkspace();

        $trashed = $this->project();
        $trashed->trash($user);
        self::assertSame(404, $this->handle($trashed, 'public-token')->getStatusCode());

        $archived = $this->project();
        $archived->setStatus(VisualStudioProjectEntity::STATUS_ARCHIVED);
        self::assertSame(404, $this->handle($archived, 'public-token')->getStatusCode());
    }
}
