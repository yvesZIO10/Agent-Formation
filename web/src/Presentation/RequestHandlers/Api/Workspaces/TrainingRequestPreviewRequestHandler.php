<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\ScenarioPreviews;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\Entities\TrainingScenarioEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Stream;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/** The preview of one step of one version, decrypted for the canvas. Never cached by anyone but the browser. */
#[Route(path: '/[uuid:id]/training-requests/[uuid:rid]/previews/[i:version]/[i:step]', method: RequestMethod::GET)]
class TrainingRequestPreviewRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private ScenarioPreviews $previews,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));

        $training = $this->em->find(TrainingRequestEntity::class, new Id($request->getAttribute('rid')));
        if (!$training instanceof TrainingRequestEntity || !$training->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'rid');
        }

        $scenario = $this->em->getRepository(TrainingScenarioEntity::class)
            ->findOneBy(['trainingRequest' => $training, 'number' => (int) $request->getAttribute('version')]);
        $preview = $scenario instanceof TrainingScenarioEntity ? ($this->previews->of($scenario)[(int) $request->getAttribute('step')] ?? null) : null;
        if ($preview === null) {
            throw new NotFoundException(param: 'step');
        }

        $stream = new Stream('php://temp', 'wb+');
        $stream->write($this->previews->read($preview));
        $stream->rewind();

        return new Response($stream, StatusCode::OK, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
