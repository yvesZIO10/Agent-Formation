<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Application\Services\Credits;
use Billing\Application\Services\PlanEntitlements;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Laminas\Diactoros\Stream;
use Learning\Application\WebinarBroadcastService;
use Learning\Application\WebinarDeckService;
use Learning\Application\Webinars;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * Company Webinar Studio API (Lot 10): create, edit, schedule, duplicate, delete,
 * manage ordered Run-of-Show slide decks, publish chaptered replays, inspect funnel analytics
 * and export registrants as CSV. Restricted to creators, admins and owners.
 */
#[Route(path: '/[uuid:id]/webinars', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/webinars', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/slides', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/access', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/deck/prepare', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/audio/render', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/duplicate', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/replay', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/analytics', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/registrations/[uuid:regId]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/registrants.csv', method: RequestMethod::GET)]
class WebinarsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Webinars $webinars,
        private WebinarDeckService $deckService,
        private WebinarBroadcastService $broadcast,
        private Credits $credits,
        private ?PlanEntitlements $entitlements = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
        $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_LIVE_AGENTS);

        $method = $request->getMethod();
        $wid = $request->getAttribute('wid');
        $path = $request->getUri()->getPath();

        if ($wid === null) {
            if ($method === RequestMethod::POST->value) {
                $this->entitlements?->assertWithinQuota(
                    $workspace,
                    PlanEntitlements::QUOTA_LIVE_AGENTS_CAP,
                    count($this->webinars->list($workspace)),
                    'agents live / webinaires',
                );
                $body = self::body($request);
                try {
                    $created = $this->webinars->create($workspace, $user, $body);
                } catch (InvalidArgumentException $e) {
                    throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_webinar');
                }

                return new JsonResponse(['data' => $created], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
            }

            return new JsonResponse(['data' => $this->webinars->list($workspace)], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::POST->value && str_ends_with($path, '/deck/prepare')) {
            $body = self::body($request);
            $kbItemId = is_string($body['kb_item_id'] ?? null) ? trim($body['kb_item_id']) : '';
            $generateScripts = !array_key_exists('generate_scripts', $body) || (bool) $body['generate_scripts'];
            try {
                $prepared = $this->deckService->prepareDeckFromKbItem($workspace, $user, (string) $wid, $kbItemId, $generateScripts);
            } catch (InvalidArgumentException | \RuntimeException $e) {
                throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_webinar_deck');
            }
            $updated = $this->webinars->find($workspace, (string) $wid);

            return new JsonResponse([
                'data' => $updated,
                'deck' => $prepared,
            ], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::POST->value && str_ends_with($path, '/audio/render')) {
            if ($workspace->getEntitledSubscription() === null) {
                throw new HttpException(
                    message: 'This company has no active subscription.',
                    statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                    errorCode: 'subscription_required',
                );
            }
            $this->credits->assertCanConsume($workspace, null, $user->getId());
            try {
                $rendered = $this->broadcast->renderSlideAudio($workspace, (string) $wid);
            } catch (InvalidArgumentException | \RuntimeException $e) {
                throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'webinar_audio_render_failed');
            }
            $updated = $this->webinars->find($workspace, (string) $wid);

            return new JsonResponse([
                'data' => $updated,
                'audio' => $rendered,
            ], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::POST->value && str_ends_with($path, '/duplicate')) {
            $copy = $this->webinars->duplicate($workspace, $user, (string) $wid)
                ?? throw new NotFoundException(param: 'wid');

            return new JsonResponse(['data' => $copy], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::POST->value && str_ends_with($path, '/replay')) {
            $updated = $this->webinars->publishReplay($workspace, $user, (string) $wid)
                ?? throw new NotFoundException(param: 'wid');

            return new JsonResponse(['data' => $updated], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::GET->value && str_ends_with($path, '/analytics')) {
            $report = $this->webinars->analytics($workspace, (string) $wid)
                ?? throw new NotFoundException(param: 'wid');

            return new JsonResponse(['data' => $report], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::GET->value && str_ends_with($path, '/registrants.csv')) {
            $csv = $this->webinars->exportRegistrantsCsv($workspace, (string) $wid)
                ?? throw new NotFoundException(param: 'wid');
            $stream = new Stream('php://temp', 'wb+');
            $stream->write($csv);
            $stream->rewind();

            return new Response($stream, StatusCode::OK, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="webinaire-inscrits.csv"',
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        if ($method === RequestMethod::PUT->value && str_ends_with($path, '/access')) {
            $body = self::body($request);
            $rules = is_array($body['rules'] ?? null) ? $body['rules'] : [];
            $visibility = is_string($body['visibility'] ?? null) ? $body['visibility'] : null;
            $showInCatalogue = array_key_exists('show_in_catalogue', $body) ? (bool) $body['show_in_catalogue'] : null;
            $updated = $this->webinars->updateAccess($workspace, $user, (string) $wid, $rules, $visibility, $showInCatalogue);
            if ($updated === null) {
                throw new NotFoundException(param: 'wid');
            }

            return new JsonResponse(['data' => $updated], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::PUT->value && str_ends_with($path, '/slides')) {
            $body = self::body($request);
            $slides = is_array($body['slides'] ?? null) ? $body['slides'] : [];
            try {
                $updated = $this->webinars->replaceSlides($workspace, $user, (string) $wid, $slides);
            } catch (InvalidArgumentException $e) {
                throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_webinar_slides');
            }
            if ($updated === null) {
                throw new NotFoundException(param: 'wid');
            }

            return new JsonResponse(['data' => $updated], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::PATCH->value) {
            try {
                $updated = $this->webinars->update($workspace, $user, (string) $wid, self::body($request));
            } catch (InvalidArgumentException $e) {
                throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_webinar');
            }
            if ($updated === null) {
                throw new NotFoundException(param: 'wid');
            }

            return new JsonResponse(['data' => $updated], headers: ['Cache-Control' => 'no-store']);
        }

        $regId = $request->getAttribute('regId');
        if ($method === RequestMethod::DELETE->value && is_string($regId) && $regId !== '') {
            if (!$this->webinars->deleteRegistration($workspace, (string) $wid, $regId)) {
                throw new NotFoundException(param: 'regId');
            }

            return new JsonResponse(['deleted' => true], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::DELETE->value) {
            if (!$this->webinars->delete($workspace, $user, (string) $wid)) {
                throw new NotFoundException(param: 'wid');
            }

            return new JsonResponse(['deleted' => true], headers: ['Cache-Control' => 'no-store']);
        }

        $view = $this->webinars->find($workspace, (string) $wid)
            ?? throw new NotFoundException(param: 'wid');

        return new JsonResponse(['data' => $view], headers: ['Cache-Control' => 'no-store']);
    }

    /** @return array<string,mixed> */
    private static function body(ServerRequestInterface $request): array
    {
        $decoded = json_decode((string) json_encode($request->getParsedBody()), true);

        return is_array($decoded) ? $decoded : [];
    }
}
