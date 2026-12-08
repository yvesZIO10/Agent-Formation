<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Users;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;

/**
 * Super-admin support action: disables and clears 2FA TOTP & recovery codes for a user
 * who lost their authenticator device, recorded in the signed HMAC audit ledger.
 */
#[Route(path: '/[uuid:id]/reset-2fa', method: RequestMethod::POST)]
class ResetUserTwoFactorRequestHandler extends UserApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $admin */
        $admin = $request->getAttribute(UserEntity::class);
        $id = (string) $request->getAttribute('id');

        try {
            /** @var UserEntity $target */
            $target = $this->dispatcher->dispatch(new ReadUserCommand($id));
        } catch (UserNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        $bytes = Uuid::fromString((string) $target->getId()->getValue())->getBytes();
        $db = $this->em->getConnection();
        $db->executeStatement('DELETE FROM user_totp_recovery_code WHERE user_id = ?', [$bytes], [ParameterType::BINARY]);
        $db->executeStatement('DELETE FROM user_totp WHERE user_id = ?', [$bytes], [ParameterType::BINARY]);

        $this->audit->recordBestEffort(
            'admin.user.2fa_reset',
            'success',
            'user',
            (string) $admin->getId()->getValue(),
            'user',
            (string) $target->getId()->getValue(),
            null,
            ['action' => 'reset_2fa'],
        );

        return new JsonResponse(['data' => ['two_factor_enabled' => false]]);
    }
}
