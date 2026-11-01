<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Easy\Container\Attributes\Inject;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\ByokProvider;
use Workspace\Infrastructure\Security\ByokKeyContext;
use Workspace\Infrastructure\Security\ByokSecretCipher;

class ByokMiddleware implements MiddlewareInterface
{
    public function __construct(
        private ByokSecretCipher $cipher,
        private ByokKeyContext $context,
        #[Inject('option.openai.custom_keys_enabled')]
        private bool $isOpenAiCustomKeysEnabled = false,
        #[Inject('option.anthropic.custom_keys_enabled')]
        private bool $isAnthropicCustomKeysEnabled = false,
    ) {
    }

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        // A long-running worker must never retain a previous tenant's key.
        $this->context->clear();

        try {
            if ($workspace && $this->isOpenAiCustomKeysEnabled) {
                $this->context->set(
                    ByokProvider::OpenAI,
                    $this->cipher->decrypt(
                        (string) $workspace->getId(),
                        ByokProvider::OpenAI,
                        $workspace->getOpenaiApiKey(),
                    ),
                );
            }

            if ($workspace && $this->isAnthropicCustomKeysEnabled) {
                $this->context->set(
                    ByokProvider::Anthropic,
                    $this->cipher->decrypt(
                        (string) $workspace->getId(),
                        ByokProvider::Anthropic,
                        $workspace->getAnthropicApiKey(),
                    ),
                );
            }

            return $handler->handle($request);
        } finally {
            $this->context->clear();
        }
    }
}
