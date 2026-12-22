<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Auth;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Response\Api\Auth\AuthResponse;
use Presentation\Response\JsonResponse;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Middlewares\CaptchaMiddleware;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\IpService;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use User\Application\Commands\CreateUserCommand;
use User\Application\Services\AuthenticationRateLimiter;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\EmailTakenException;

#[Middleware(ClientIpMiddleware::class)]
#[Middleware(CaptchaMiddleware::class)]
#[Route(path: '/signup', method: RequestMethod::POST)]
class SignupRequestHandler extends AuthApi implements
    RequestHandlerInterface
{
    private const SIGNUPS_PER_HOUR_IP = 10;

    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private IpService $ipService,
        private AuthenticationRateLimiter $rateLimiter,
        private PersistentRateLimiter $limiter,
        #[Inject('option.site.user_accounts_enabled')]
        private bool $userAccountsEnabled = true,
        #[Inject('option.site.user_signup_enabled')]
        private bool $userSignupEnabled = true,
        #[Inject('option.site.phone_requirement_policy')]
        private string $phoneRequirementPolicy = 'none',
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $ip = $request->getAttribute(ClientIpMiddleware::class);
        $clientIp = is_string($ip) && $ip !== '' ? $ip : 'unknown';
        $decision = $this->limiter->consume('auth-signup-ip', $clientIp, self::SIGNUPS_PER_HOUR_IP, 3600);
        if (!$decision->allowed) {
            return new JsonResponse(
                ['code' => 'too_many_requests', 'message' => 'Too many sign-up attempts. Try again later.'],
                StatusCode::TOO_MANY_REQUESTS,
                ['Retry-After' => (string) max(1, $decision->retryAfter)],
            );
        }

        $this->validateRequest($request);
        $payload = (object) $request->getParsedBody();

        // Limited even when the captcha is off: per e-mail and per network address.
        $retryAfter = $this->rateLimiter->consumeSignup(
            (string) $payload->email,
            (string) ($request->getAttribute(ClientIpMiddleware::class) ?: 'unknown'),
        );
        if ($retryAfter > 0) {
            return new JsonResponse(
                ['message' => function_exists('__') ? __('Too many requests. Please try again later.') : 'Trop de tentatives. Veuillez réessayer plus tard.'],
                StatusCode::TOO_MANY_REQUESTS,
                ['Retry-After' => (string) $retryAfter],
            );
        }

        $cmd = new CreateUserCommand(
            $payload->email,
            $payload->first_name,
            $payload->last_name
        );

        $cmd->setPassword($payload->password);
        // A buyer of the market place (lot 6, palier 6, PR 3) signs up with no company.
        $cmd->buyer = ($payload->buyer ?? false) === true;
        $cmd->workspaceName = $cmd->buyer ? null : trim($payload->company);

        if (
            property_exists($payload, 'phone_number')
            && $payload->phone_number !== ''
        ) {
            $cmd->setPhoneNumber($payload->phone_number);
        }

        if (property_exists($payload, 'locale')) {
            $cmd->setLanguage($payload->locale);
        }

        if ($ip) {
            $cmd->setIp($ip);

            $ipInfo = $this->ipService->getIpInfo($ip);
            if ($ipInfo && $ipInfo['countryCode']) {
                $cmd->setCountryCode($ipInfo['countryCode']);
            }

            if ($ipInfo && $ipInfo['cityName']) {
                $cmd->setCityName($ipInfo['cityName']);
            }
        }

        try {
            /** @var UserEntity $user */
            $user = $this->dispatcher->dispatch($cmd);
        } catch (EmailTakenException $th) {
            throw new HttpException(
                statusCode: StatusCode::CONFLICT,
                param: 'email',
                previous: $th
            );
        }

        return new AuthResponse($user);
    }

    /** @return array<string,mixed> */
    private function payloadOf(ServerRequestInterface $req): array
    {
        $body = json_decode((string) json_encode($req->getParsedBody()), true);

        return is_array($body) ? $body : [];
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        if (!$this->userAccountsEnabled || !$this->userSignupEnabled) {
            throw new NotFoundException();
        }

        $rules = [
            'first_name' => 'required|string|max:50',
            'last_name' => 'required|string|max:50',
            'company' => (($this->payloadOf($req)['buyer'] ?? false) === true ? '' : 'required|') . 'string|max:50|regex:/\S/',
            'email' => 'required|email',
            // Not the e-mail, not a common password: the shared policy (C2-03).
            'password' => 'required|string|min:8|max:128'
                . '|regex:/\A[^\x00]*\z/D|different:email|uncommon_password',
            'locale' => 'string|max:5',
        ];

        if ($this->phoneRequirementPolicy === 'relaxed') {
            $rules['phone_number'] = 'string|max:30';
        } elseif ($this->phoneRequirementPolicy === 'strict') {
            $rules['phone_number'] = 'required|string|max:30';
        }

        $this->validator->validateRequest($req, $rules);
    }
}
