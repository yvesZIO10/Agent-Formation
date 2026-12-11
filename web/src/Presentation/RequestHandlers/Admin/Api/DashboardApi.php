<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Agent\Infrastructure\FilmStudioHeartbeat;
use Billing\Application\Commands\CountPlansCommand;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Learning\Application\ComposioConnector;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

/** What the platform still lacks to sell: yes or no, never a key. */
#[Route(path: '/dashboard', method: RequestMethod::GET)]
class DashboardApi extends AdminApi implements RequestHandlerInterface
{
    /** @param array<mixed> $site */
    public function __construct(
        private Dispatcher $dispatcher,
        private ComposioConnector $composio,
        #[Inject('option.paystack.secret_key')]
        private ?string $paystackKey = null,
        #[Inject('option.anthropic.api_key')]
        private ?string $anthropicKey = null,
        #[Inject('option.openai.api_key')]
        private ?string $openaiKey = null,
        #[Inject('option.openrouter.api_key')]
        private ?string $openrouterKey = null,
        #[Inject('option.site')]
        private array $site = [],
        private ?FilmStudioHeartbeat $studio = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $films = $this->studio === null ? null : StatusApi::films($this->studio, 0, trim((string) $this->anthropicKey) !== '');

        return new JsonResponse([
            'setup' => [
                'plans' => $this->dispatcher->dispatch(new CountPlansCommand()) > 0,
                'payments' => (bool) $this->paystackKey,
                'company' => $this->site !== [],
                'claude' => (bool) $this->anthropicKey,
                'openai' => trim((string) $this->openaiKey) !== '',
                'openrouter' => trim((string) $this->openrouterKey) !== '',
                'composio' => $this->composio->isConfigured(),
                // The film studio answers and has a key to work with: a key alone makes no film.
                'films' => $films !== null && $films['studio'] === 'healthy' && $films['key'],
            ],
        ]);
    }
}
