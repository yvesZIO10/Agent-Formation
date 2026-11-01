<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessDrafts;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** The AI draws a process from a sentence (trou n°13, lot 4); nothing is saved. */
#[Route(path: '/drafts', method: RequestMethod::POST)]
final class DrawProcessRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessDrafts $drafts,
        private WorkspaceAccessControl $access,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        if (!$this->access->canManageWorkspace($user, $workspace)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
        $body = json_decode(json_encode($request->getParsedBody() ?? []), true);
        $description = mb_substr(trim((string) ($body['description'] ?? '')), 0, 2000);
        if ($description === '') {
            throw new ValidationException(__('Describe the process to draw.'), 'description');
        }
        $agents = array_values(array_filter(array_map(
            static fn (mixed $agent): array => [
                'id' => (string) ($agent['id'] ?? ''), 'name' => (string) ($agent['name'] ?? ''),
            ],
            array_slice((array) ($body['agents'] ?? []), 0, 50),
        ), static fn (array $agent): bool => $agent['id'] !== '' && $agent['name'] !== ''));
        try {
            $drawing = $this->drafts->draw($workspace, $description, $agents, $user->getLanguage()->value);
        } catch (Throwable $error) {
            error_log('process draft: ' . $error->getMessage());
            $message = __('The AI could not draw this process. Try again, or describe it differently.');
            throw new ValidationException($message, 'description', previous: $error);
        }

        return new JsonResponse($drawing);
    }
}
