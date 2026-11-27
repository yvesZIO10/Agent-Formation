<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Assistant\Application\LearnerAssistant;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;

/**
 * Executes the single learner-safe RAG tool (`search_courses`) during a Live Voice call,
 * strictly bounded to the courses the learner or buyer is entitled to read.
 */
#[Route(path: '/[uuid:id]/assistant/voice/tools', method: RequestMethod::POST)]
class AssistantVoiceToolsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private LearnerAssistant $assistant,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'));
        if ($workspace->getEntitledSubscription() === null) {
            throw new HttpException(
                message: 'This company has no active subscription.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'subscription_required',
            );
        }

        $this->validator->validateRequest($request, [
            'call_id' => 'required|string|max:64',
            'name' => 'required|string|max:64',
            'arguments' => 'nullable|string|max:20000',
        ]);
        $body = (array) $request->getParsedBody();
        $name = (string) $body['name'];
        if ($name !== 'search_courses') {
            throw new ValidationException('Unsupported learner voice tool.', 'name');
        }
        $input = json_decode(trim((string) ($body['arguments'] ?? '')) ?: '{}', true);
        if (!is_array($input)) {
            $input = [];
        }

        $courses = $this->assistant->readableIn($workspace, $user);
        $course = is_string($body['course'] ?? null) && Uuid::isValid($body['course']) && in_array(strtolower($body['course']), $courses, true)
            ? strtolower($body['course'])
            : null;
        $lesson = $course !== null && is_string($body['lesson'] ?? null) && Uuid::isValid($body['lesson'])
            ? strtolower($body['lesson'])
            : null;

        $found = $this->assistant->searchForVoice(
            $workspace,
            $courses,
            (string) ($input['query'] ?? ''),
            $course,
            $lesson,
        );

        return new JsonResponse([
            'message_id' => null,
            'tool_call' => [
                'tool_call_id' => (string) $body['call_id'],
                'name' => $name,
                'status' => 'done',
                'result' => ['sources' => $found['sources']],
            ],
            'output' => json_encode(
                $found['extracts'] === []
                    ? ['found' => false, 'message' => 'Aucun extrait pertinent trouvé dans les formations accessibles.']
                    : ['found' => true, 'extracts' => $found['extracts']],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
            ),
        ]);
    }
}
