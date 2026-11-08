<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\ScenarioPreviews;
use Agent\Domain\Entities\TrainingScenarioEntity;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Every version of the scenario of a thread's request, for the canvas: its
 * document, where it comes from, its rehearsal and the steps with a preview.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/request/versions', method: RequestMethod::GET)]
class ConversationScenarioVersionsRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private ScenarioPreviews $previews,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $training = $this->conversation($this->em, $request, $this->workspace($this->ac, $request))->getTrainingRequest();
        if ($training === null) {
            return new JsonResponse(['data' => []]);
        }

        $current = $training->getCurrentScenario()?->getNumber();
        $versions = $this->em->getRepository(TrainingScenarioEntity::class)->findBy(['trainingRequest' => $training], ['number' => 'ASC']);

        return new JsonResponse(['data' => array_map(fn(TrainingScenarioEntity $v): array => [
            'number' => $v->getNumber(),
            'current' => $v->getNumber() === $current,
            'source' => $v->getSource(),
            'rehearsal' => $v->getRehearsal()->value,
            'created_at' => $v->getCreatedAt()->format(DateTimeInterface::ATOM),
            'introduction' => (string) ($v->getScenario()['introduction'] ?? ''),
            'conclusion' => (string) ($v->getScenario()['conclusion'] ?? ''),
            'etapes' => $v->getScenario()['etapes'] ?? [],
            'previews' => array_keys($this->previews->of($v)),
        ], $versions)]);
    }
}
