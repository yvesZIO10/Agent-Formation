<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Catalogue;
use Learning\Application\LessonLocked;
use Learning\Application\MirrorSandbox;
use Learning\Application\MirrorSandboxExpiredException;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;

/**
 * Lot 13, PR 13.3: DemoBox Mirror Niveau 2 ephemeral sandbox API
 * (Pro / Enterprise only, hard 10-min cap, per-minute credit metering,
 * strict `workspace_id` + `user_id` ownership isolation).
 */
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/mirror-n2/sessions', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/mirror-n2/sessions/[uuid:sid]/frame', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/mirror-n2/sessions/[uuid:sid]/action', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/mirror-n2/sessions/[uuid:sid]/verify', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/mirror-n2/sessions/[uuid:sid]', method: RequestMethod::DELETE)]
class CatalogueMirrorSandboxRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Catalogue $catalogue,
        private MirrorSandbox $sandbox,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'), $request->getAttribute('kid'));
        $course = $this->catalogue->find($request->getAttribute('kid'), $workspace, $user) ?? throw new NotFoundException(param: 'kid');
        $lesson = $this->lessonFor($course, $request, $user);
        if ($lesson === null || $lesson->getType() !== LessonEntity::SIMULATION) {
            throw new NotFoundException(param: 'lid');
        }

        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        $sid = $request->getAttribute('sid');

        try {
            // POST .../mirror-n2/sessions -> start ephemeral N2 sandbox
            if ($method === RequestMethod::POST->value && $sid === null) {
                $body = json_decode((string) json_encode($request->getParsedBody()), true);
                $overrideUrl = is_array($body) && is_string($body['target_url'] ?? null) ? $body['target_url'] : null;
                $started = $this->sandbox->start($course, $lesson, $user, $overrideUrl);

                return new JsonResponse(['data' => $started], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
            }

            if (!is_string($sid) || trim($sid) === '') {
                throw new NotFoundException(param: 'sid');
            }

            $session = $this->sandbox->findOwned($workspace, $lesson, $user, $sid);
            if ($session === null) {
                throw new NotFoundException(param: 'sid');
            }

            // GET .../frame -> stream JPEG snapshot
            if ($method === RequestMethod::GET->value && str_ends_with($path, '/frame')) {
                $jpeg = $this->sandbox->fetchFrame($session);
                $response = new Response(
                    status: StatusCode::OK,
                    headers: [
                        'Content-Type' => 'image/jpeg',
                        'Content-Length' => (string) strlen($jpeg),
                        'Cache-Control' => 'no-store, private',
                    ],
                );
                $response->getBody()->write($jpeg);
                $response->getBody()->rewind();

                return $response;
            }

            // DELETE .../sessions/{sid} -> close & meter
            if ($method === RequestMethod::DELETE->value) {
                $closed = $this->sandbox->close($session, false);

                return new JsonResponse(['data' => $closed], headers: ['Cache-Control' => 'no-store']);
            }

            $body = json_decode((string) json_encode($request->getParsedBody()), true);
            $payload = is_array($body) ? $body : [];

            // POST .../action -> forward guarded gesture
            if ($method === RequestMethod::POST->value && str_ends_with($path, '/action')) {
                $result = $this->sandbox->act($session, $payload);

                return new JsonResponse(['data' => $result], headers: ['Cache-Control' => 'no-store']);
            }

            // POST .../verify -> hybrid DOM + vision step verification
            if ($method === RequestMethod::POST->value && str_ends_with($path, '/verify')) {
                $result = $this->sandbox->verify($course, $session, $payload);
                if ((bool) ($result['completed'] ?? false)) {
                    $this->catalogue->record($course, $lesson, $user, null, false);
                }

                return new JsonResponse(
                    [
                        'data' => $result,
                        'course' => (bool) ($result['completed'] ?? false) ? $this->catalogue->view($course, $user) : null,
                    ],
                    headers: ['Cache-Control' => 'no-store'],
                );
            }

            throw new NotFoundException();
        } catch (FeatureNotIncludedException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::FORBIDDEN,
                errorCode: 'feature_not_included',
                previous: $e,
            );
        } catch (InsufficientCreditsException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::PAYMENT_REQUIRED,
                errorCode: $e->member ? 'member_credits_exhausted' : 'credits_exhausted',
                previous: $e,
            );
        } catch (MirrorSandboxExpiredException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::GONE,
                errorCode: 'mirror_sandbox_expired',
                previous: $e,
            );
        } catch (InvalidArgumentException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_mirror_sandbox_request',
                previous: $e,
            );
        } catch (RuntimeException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::BAD_GATEWAY,
                errorCode: 'mirror_sandbox_unavailable',
                previous: $e,
            );
        }
    }

    private function lessonFor(CourseEntity $course, ServerRequestInterface $request, UserEntity $user): ?LessonEntity
    {
        try {
            return $this->catalogue->lesson($course, (string) $request->getAttribute('lid'), $user);
        } catch (LessonLocked $locked) {
            throw new HttpException(
                message: $locked->getMessage(),
                statusCode: StatusCode::FORBIDDEN,
                errorCode: $locked->scope === LessonLocked::COURSE ? 'course_locked' : 'lesson_locked',
                previous: $locked,
            );
        }
    }
}
