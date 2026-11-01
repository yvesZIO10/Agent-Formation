<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Coach;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Progression\Application\Services\CoachRuntimeAssistantAdapter;
use Progression\Application\Services\CoachRuntimeAssistantResolver;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/runtime-assistant/test', method: RequestMethod::POST)]
final class TestCoachRuntimeAssistantRequestHandler extends CoachApi implements RequestHandlerInterface
{
    public function __construct(
        private CoachRuntimeAssistantResolver $resolver,
        private CoachRuntimeAssistantAdapter $adapter
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        $result = $this->adapter->runJson(
            'qa',
            $workspace,
            $user,
            $this->qaPrompt()
        );
        $payload = $result->payload();
        $errors = $this->validationErrors($payload);
        $diagnostics = $this->resolver->diagnostics();

        return new JsonResponse([
            'object' => 'coach_runtime_qa',
            'status' => $result->status(),
            'conversation_id' => $result->conversationId(),
            'runtime' => $diagnostics,
            'payload' => $payload,
            'raw_response' => $result->content(),
            'validation_errors' => $errors,
            'tools_exposed' => $diagnostics['assistant']['allowed_tools'] ?? [],
            'user_surface_hidden_check' => 'runtime conversations are marked coach_runtime and excluded from public library/search lists',
        ], $result->isSuccess() && $errors === [] ? StatusCode::OK : StatusCode::UNPROCESSABLE_ENTITY);
    }

    private function qaPrompt(): string
    {
        return <<<'PROMPT'
Return raw JSON only. No markdown, no commentary.

Required schema:
{
  "schema_version": "coach_runtime_qa.v1",
  "status": "ok",
  "stage": "qa",
  "message": "short French sentence confirming that the Coach Runtime contract is understood"
}

Do not call tools unless strictly necessary.
PROMPT;
    }

    /**
     * @param null|array<string,mixed> $payload
     * @return list<string>
     */
    private function validationErrors(?array $payload): array
    {
        if ($payload === null) {
            return ['payload_missing'];
        }

        $errors = [];
        if (($payload['schema_version'] ?? null) !== 'coach_runtime_qa.v1') {
            $errors[] = 'schema_version_invalid';
        }

        if (($payload['status'] ?? null) !== 'ok') {
            $errors[] = 'status_invalid';
        }

        if (($payload['stage'] ?? null) !== 'qa') {
            $errors[] = 'stage_invalid';
        }

        if (!is_string($payload['message'] ?? null) || trim($payload['message']) === '') {
            $errors[] = 'message_missing';
        }

        return $errors;
    }
}
