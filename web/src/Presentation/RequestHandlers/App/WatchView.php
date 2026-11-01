<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Presentation\Services\ChatModelDirectory;
use Presentation\Services\ChatFeatureGate;
use AgentWork\Infrastructure\RuntimeProfile;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Watch\Application\Services\WatchFeatureGate;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * « Routines » : ce qui tourne sans la personne. Les veilles y vivent, et les
 * routines d'Agent à côté. L'ancienne adresse /veille y renvoie.
 */
#[Route(path: '/routines', method: RequestMethod::GET)]
#[Route(path: '/veille', method: RequestMethod::GET)]
final class WatchView extends AppView implements RequestHandlerInterface
{
    /** Upload types the Chat composer accepts when document search is sold. */
    private const EMBEDDING_FILE_TYPES = [
        '.pdf', '.json', 'text/*', '.doc', '.docx',
        '.odt', '.xml', '.yml', '.yaml', '.csv',
    ];

    public function __construct(
        private WatchFeatureGate $feature,
        private ChatModelDirectory $models,
        private ChatFeatureGate $chat,
        private RuntimeProfile $agents,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (str_ends_with($request->getUri()->getPath(), '/veille')) {
            $query = $request->getUri()->getQuery();
            return new RedirectResponse('/app/routines' . ($query !== '' ? '?' . $query : ''));
        }

        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $watch = $this->feature->isEnabledFor($workspace);
        $agents = $workspace instanceof WorkspaceEntity && $this->agents->enabled((string) $workspace->getId());
        if (!$watch && !$agents) {
            return new RedirectResponse('/app');
        }

        return new ViewResponse('/templates/app/veille.twig', [
            'watch_enabled' => $watch,
            'agents_enabled' => $agents,
            'initial_folder_id' => trim((string) ($request->getQueryParams()['folder_id'] ?? '')),
            'initial_watch_id' => trim((string) ($request->getQueryParams()['watch_id'] ?? '')),
            // Une routine proposée par le chat, à reprendre dans le formulaire.
            'initial_proposal_id' => preg_match('/^[0-9a-f-]{36}$/D', (string) ($request->getQueryParams()['proposal'] ?? '')) ? (string) $request->getQueryParams()['proposal'] : '',
            // The briefing hosts the real Chat composer, so it needs the very
            // same catalogue and upload rules as the Chat page.
            'chat_services' => $this->chat->isEnabledFor($workspace)
                ? $this->models->services($workspace)
                : [],
            'chat_file_types' => $this->embeddingEnabled($workspace) ? self::EMBEDDING_FILE_TYPES : [],
        ]);
    }

    private function embeddingEnabled(?WorkspaceEntity $workspace): bool
    {
        if (!$this->chat->isEnabledFor($workspace)) {
            return false;
        }

        return (bool) ($workspace
            ?->getSubscription()
            ?->getPlan()
            ->getConfig()
            ->tools['embedding_search'] ?? false);
    }
}
