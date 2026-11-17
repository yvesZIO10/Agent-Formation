<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Moderation;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * The moderation of the whole platform, for the super-admin (lot 6, palier 7, PR 2): the messages reported in every
 * company, those left more than 7 days on top; the courses on sale reported from the shop window; those hidden;
 * the journal of the gestures. The super-admin hides, keeps or restores, as « la plateforme ».
 */
#[Route(path: '/moderation', method: RequestMethod::GET)]
#[Route(path: '/moderation/[review|question|answer:kind]/[uuid:iid]/[hide|restore|keep:action]', method: RequestMethod::POST)]
#[Route(path: '/moderation/listing/[uuid:iid]/[withdraw|keep:action]', method: RequestMethod::POST)]
class PlatformModerationRequestHandler extends AdminApi implements RequestHandlerInterface
{
    public function __construct(private Moderation $moderation)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $reason = is_array($body) ? ($body['reason'] ?? null) : null;
        $action = $request->getAttribute('action');

        try {
            if ($action !== null && str_contains($request->getUri()->getPath(), '/moderation/listing/')) {
                $this->moderation->actListing((string) $request->getAttribute('iid'), (string) $action, $reason, $user);
            } elseif ($action !== null) {
                $this->moderation->act(null, $user, (string) $request->getAttribute('kind'), (string) $request->getAttribute('iid'), (string) $action, $reason);
            }
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_report');
        }

        return new JsonResponse(['data' => $this->moderation->queue() + [
            'listings' => $this->moderation->listings(),
            'journal' => $this->moderation->journal(),
            'late_days' => Moderation::LATE_DAYS,
        ]], headers: ['Cache-Control' => 'no-store']);
    }
}
