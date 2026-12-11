<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Account;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Presentation\Response\JsonResponse;
use User\Application\Commands\DeleteAccountCommand;
use User\Application\Services\AuthenticationRateLimiter;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AccountDeletionBlockedException;
use User\Domain\Exceptions\InvalidPasswordException;
use User\Domain\ValueObjects\Role;

#[Route(path: '/', method: RequestMethod::DELETE)]
class DeleteAccountRequestHandler extends AccountApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private WorkspaceScope $scope,
        private AuthenticationRateLimiter $rateLimiter,
        #[Inject('option.site.allow_account_deletion')]
        private bool $allowAccountDeletion = false,
    ) {
    }

    /**
     * @throws ValidationException
     * @throws HttpException
     * @throws NoHandlerFoundException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->allowAccountDeletion) {
            throw new HttpException(
                'Account deletion is disabled.',
                StatusCode::FORBIDDEN
            );
        }

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $this->validateRequest($request, $user);

        if ($this->rateLimiter->consumeReauthentication((string) $user->getId()->getValue()) > 0) {
            throw new HttpException('Too many requests. Please try again later.', StatusCode::TOO_MANY_REQUESTS);
        }

        $payload = (object) ($request->getParsedBody() ?? []);
        $password = isset($payload->password) ? (string) $payload->password : null;
        $confirmation = isset($payload->confirmation)
            ? (string) $payload->confirmation
            : '';
        $emailConfirmation = isset($payload->email_confirmation)
            ? (string) $payload->email_confirmation
            : null;

        $cmd = new DeleteAccountCommand(
            $user,
            $password,
            $confirmation,
            $emailConfirmation
        );

        try {
            // Spans every workspace the person owns.
            $receipt = $this->scope->global(fn() => $this->dispatcher->dispatch($cmd));
        } catch (InvalidPasswordException $th) {
            throw new HttpException(
                'The password you entered is incorrect.',
                StatusCode::FORBIDDEN,
                'password',
                $th
            );
        } catch (AccountDeletionBlockedException $th) {
            throw new HttpException(
                message: 'Account deletion cannot be completed.',
                statusCode: StatusCode::FORBIDDEN,
                errorCode: 'account_deletion_blocked',
                previous: $th
            );
        }

        return new JsonResponse(
            $receipt,
            StatusCode::ACCEPTED,
            ['Cache-Control' => 'no-store']
        );
    }

    /**
     * @throws ValidationException
     */
    private function validateRequest(
        ServerRequestInterface $req,
        UserEntity $user
    ): void {
        $rules = ['confirmation' => 'required|string'];

        if ($user->hasPassword()) {
            $rules['password'] = 'required|string|max:128'
                . '|regex:/\A[^\x00]*\z/D';
        } else {
            $rules['email_confirmation'] = 'required|string';
        }

        if ($rules) {
            $this->validator->validateRequest($req, $rules);
        }
    }
}
