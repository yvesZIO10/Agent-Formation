<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\CloudCaptureRunner;
use Agent\Domain\Entities\CloudBrowserSessionEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Shared\Domain\ProviderNames;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * Lot 12, PR 12.2: Runs a Cloud Capture Web pass (`explore`, `rehearse`, or `record`)
 * using an encrypted workspace browser session (`cloud_browser_session`).
 */
#[Route(path: '/[uuid:id]/cloud-sessions/[uuid:csid]/run', method: RequestMethod::POST)]
class CloudBrowserSessionRunRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private CloudCaptureRunner $runner,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(
            Permission::TRAINING_REQUEST,
            $user,
            $request->getAttribute('id'),
        );

        $session = $this->em->find(CloudBrowserSessionEntity::class, new Id($request->getAttribute('csid')));
        if (!$session instanceof CloudBrowserSessionEntity || !$session->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'csid');
        }
        $creator = $session->getCreatedBy();
        if ($creator !== null && !$creator->getId()->equals($user->getId()) && !$this->ac->canManageWorkspace($user, $workspace)) {
            throw new HttpException(
                message: 'Cette session cloud appartient à un autre créateur.',
                statusCode: StatusCode::FORBIDDEN,
            );
        }

        $body = $request->getParsedBody();
        $mode = is_object($body) && is_string($body->mode ?? null) ? trim($body->mode) : '';
        if ($mode === '') {
            throw new HttpException(
                message: 'Le mode de capture (explore, rehearse ou record) est requis.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_mode',
            );
        }

        $trainingRequest = null;
        if (is_object($body) && is_string($body->training_request_id ?? null) && trim($body->training_request_id) !== '') {
            try {
                $reqId = new Id(trim($body->training_request_id));
            } catch (InvalidArgumentException $e) {
                throw new HttpException(
                    message: 'Identifiant de demande invalide.',
                    statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                    errorCode: 'invalid_training_request_id',
                    previous: $e,
                );
            }
            $found = $this->em->find(TrainingRequestEntity::class, $reqId);
            if (!$found instanceof TrainingRequestEntity || !$found->getWorkspace()->getId()->equals($workspace->getId())) {
                throw new NotFoundException(param: 'training_request_id');
            }
            $trainingRequest = $found;
        }

        $options = [];
        if (is_object($body) && is_string($body->url ?? null) && trim($body->url) !== '') {
            $options['url'] = trim($body->url);
        }
        if (is_object($body) && is_array($body->steps ?? null)) {
            $steps = [];
            foreach ($body->steps as $item) {
                if (is_object($item)) {
                    $steps[] = (array) $item;
                } elseif (is_array($item)) {
                    $steps[] = $item;
                }
            }
            $options['steps'] = $steps;
        }
        if (is_object($body) && isset($body->capture_before_screenshots)) {
            $options['capture_before_screenshots'] = (bool) $body->capture_before_screenshots;
        }

        try {
            $result = $this->runner->run($workspace, $session, $mode, $options, $trainingRequest, $user);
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
        } catch (InvalidArgumentException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_capture_request',
                previous: $e,
            );
        } catch (RuntimeException $e) {
            $isWorkerError = (int) $e->getCode() >= 500;
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: $isWorkerError ? StatusCode::BAD_GATEWAY : StatusCode::CONFLICT,
                errorCode: $isWorkerError ? 'cloud_capture_worker_error' : 'cloud_session_unusable',
                previous: $e,
            );
        }

        return new JsonResponse(['data' => $result]);
    }
}
