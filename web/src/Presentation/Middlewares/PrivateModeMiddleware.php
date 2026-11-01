<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Ai\Application\Services\PrivateModeContext;
use Ai\Domain\ValueObjects\PrivateSessionId;
use Easy\Container\Attributes\Inject;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Reads the browser's private mode into PrivateModeContext.
 *
 * API calls carry it in the `X-Private-Mode` header; full page loads cannot
 * set headers, so the store mirrors the same value into the `private_mode`
 * cookie. The value is `on` (mode on, nothing written yet) or the session
 * uuid. Anything else, or a workspace whose plan or install does not offer
 * private mode, leaves the context inactive.
 */
class PrivateModeMiddleware implements MiddlewareInterface
{
    public const HEADER = 'X-Private-Mode';
    public const COOKIE = 'private_mode';

    public function __construct(
        private PrivateModeContext $context,

        #[Inject('option.features.private_mode.is_enabled')]
        private bool $isEnabled = false,
    ) {}

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $header = $request->getHeaderLine(self::HEADER);

        // Avatawork: a screen private mode does not cover (our Studios, the
        // Agent) says "off", so the cookie neither scopes its lists nor makes
        // what it creates temporary.
        if ($header === 'off') {
            return $handler->handle($request);
        }

        $value = $header ?: ($request->getCookieParams()[self::COOKIE] ?? null);

        if (
            is_string($value)
            && $value !== ''
            && $this->isAllowed($request)
        ) {
            if ($value === 'on') {
                $this->context->activate();
            } elseif (Uuid::isValid($value)) {
                $this->context->activate(new PrivateSessionId($value));
            }
        }

        return $handler->handle($request);
    }

    private function isAllowed(ServerRequestInterface $request): bool
    {
        if (!$this->isEnabled) {
            return false;
        }

        /** @var null|WorkspaceEntity $ws */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        return (bool) $ws?->getSubscription()?->getPlan()->getConfig()->privateMode;
    }
}
