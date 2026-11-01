<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Account;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Security\AuthenticationContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\FederatedIdentityEntity;
use User\Domain\Entities\UserEntity;

#[Route(path: '/login-methods/microsoft', method: RequestMethod::DELETE)]
final class DeleteMicrosoftLoginMethodRequestHandler extends AccountApi implements RequestHandlerInterface
{
    private const RECENT_SESSION_SECONDS = 300;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute(UserEntity::class);
        $context = $request->getAttribute(AuthenticationContext::class);
        if (
            !$user instanceof UserEntity
            || !$context instanceof AuthenticationContext
            || $context->method !== AuthenticationContext::COOKIE
            || $context->session === null
            || !$context->session->wasIssuedWithin(self::RECENT_SESSION_SECONDS)
        ) {
            throw new HttpException(
                'Sign in again before removing a sign-in method.',
                StatusCode::FORBIDDEN,
                errorCode: 'reauthentication_required',
            );
        }

        $repository = $this->entityManager->getRepository(FederatedIdentityEntity::class);
        $identity = $repository->findOneBy(['user' => $user, 'provider' => 'microsoft']);
        if (!$identity instanceof FederatedIdentityEntity) {
            return new JsonResponse(['status' => 'not_linked']);
        }
        $identityCount = count($repository->findBy(['user' => $user]));
        if (!$user->hasPassword() && $identityCount <= 1) {
            throw new HttpException(
                'Add a password or another method before removing Microsoft.',
                StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'last_login_method',
            );
        }

        $this->entityManager->remove($identity);
        $this->entityManager->flush();
        $this->audit?->recordBestEffort(
            'auth.oauth_unlink',
            'success',
            'user',
            (string) $user->getId(),
            'account',
            (string) $user->getId(),
            (string) $user->getCurrentWorkspace()->getId(),
            ['provider' => 'microsoft'],
        );

        return new JsonResponse(['status' => 'unlinked'], headers: ['Cache-Control' => 'no-store']);
    }
}
