<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Ai\Application\Agent\CapabilityProfile;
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
 * Executes strictly learner-safe tools (`CapabilityProfile::learnerSafe()` + legacy `search_courses`)
 * during a Live Voice call, enforcing server-side course & SOP ACL entitlements on every call.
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
        $profile = CapabilityProfile::learnerSafe();
        if ($name !== 'search_courses' && !$profile->allows($name)) {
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
            && $this->assistant->isLessonAccessible($workspace, $user, $course, strtolower($body['lesson']))
            ? strtolower($body['lesson'])
            : null;

        $executed = $this->assistant->executeVoiceTool(
            $workspace,
            $user,
            $courses,
            $name,
            $input,
            $course,
            $lesson,
        );

        return new JsonResponse([
            'message_id' => null,
            'tool_call' => [
                'tool_call_id' => (string) $body['call_id'],
                'name' => $name,
                'status' => $executed['failed'] ? 'failed' : 'done',
                'result' => ['sources' => $executed['sources']],
            ],
            'output' => json_encode(
                $executed['result'],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
            ),
        ]);
    }
}
