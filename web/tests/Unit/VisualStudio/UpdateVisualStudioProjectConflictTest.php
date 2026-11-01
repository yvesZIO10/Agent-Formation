<?php

declare(strict_types=1);

namespace Tests\Unit\VisualStudio;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Api\VisualStudio\UpdateVisualStudioProjectRequestHandler;
use Presentation\Validation\Validator;
use Somnambulist\Components\Validation\Factory;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Deux onglets, deux sauvegardes : celle qui repose sur une version périmée
 * est refusée (409) plutôt que d'écraser l'autre en silence.
 */
final class UpdateVisualStudioProjectConflictTest extends TestCase
{
    private function handle(array $body): array
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = new VisualStudioProjectEntity($workspace, $user, 'Campagne');
        $project->preUpdate();
        $current = $project->getUpdatedAt()->getTimestamp();

        $projects = $this->createMock(VisualStudioProjectRepositoryInterface::class);
        $projects->method('ofId')->willReturn($project);
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);

        $request = (new ServerRequest())
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute('id', (string) $project->getId())
            ->withParsedBody(array_map(
                static fn ($value) => $value === '__current__' ? $current : $value,
                $body
            ));

        $handler = new UpdateVisualStudioProjectRequestHandler(new Validator(new Factory()), $projects, $folders);

        try {
            $response = $handler->handle($request);
            return ['status' => $response->getStatusCode(), 'title' => $project->getTitle()];
        } catch (HttpException $exception) {
            return ['status' => $exception->statusCode->value, 'code' => $exception->errorCode, 'title' => $project->getTitle()];
        }
    }

    public function testAStaleVersionIsRefusedWithoutTouchingTheProject(): void
    {
        $result = $this->handle(['title' => 'Écrasé', 'expected_updated_at' => 1]);

        self::assertSame(409, $result['status']);
        self::assertSame('visual_studio_project_conflict', $result['code']);
        self::assertSame('Campagne', $result['title']);
    }

    public function testTheKnownVersionIsAccepted(): void
    {
        $result = $this->handle(['title' => 'Campagne été', 'expected_updated_at' => '__current__']);

        self::assertSame(200, $result['status']);
        self::assertSame('Campagne été', $result['title']);
    }

    public function testAClientWithoutAVersionStillSaves(): void
    {
        self::assertSame(200, $this->handle(['title' => 'Sans version'])['status']);
    }
}
