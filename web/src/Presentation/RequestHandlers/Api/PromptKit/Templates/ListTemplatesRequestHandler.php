<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\PromptKit\Templates;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Preset\Application\Commands\ListPresetsCommand;
use Preset\Application\Services\PromptKitPlanService;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\ValueObjects\Scope;
use Preset\Domain\ValueObjects\Status;
use Preset\Domain\ValueObjects\Type;
use Presentation\Resources\Api\PromptKitTemplateResource;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/', method: RequestMethod::GET)]
class ListTemplatesRequestHandler extends TemplateApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private PromptKitPlanService $plans,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        if (!$this->plans->isEnabled($workspace)) {
            return new JsonResponse([
                'object' => 'promptkit_template_list',
                'data' => [],
                'system' => [],
                'mine' => [],
                'workspace' => [],
            ]);
        }

        $params = (object) $request->getQueryParams();

        $system = $this->listSystemTemplates($params);
        $mine = $this->listOwnedTemplates($workspace, $user, $params);
        $shared = $this->listWorkspaceTemplates($workspace, $user, $params);

        $seen = [];
        $map = static function (array $items) use (&$seen): array {
            $output = [];

            foreach ($items as $item) {
                $id = (string) $item->getId()->getValue();
                if (isset($seen[$id])) {
                    continue;
                }

                $seen[$id] = true;
                $output[] = new PromptKitTemplateResource($item);
            }

            return $output;
        };

        $groups = [
            'system' => $map($system),
            'mine' => $map($mine),
            'workspace' => $map($shared),
        ];

        return new JsonResponse([
            'object' => 'promptkit_template_list',

            // The three groups drive the PromptKit library, which shows them
            // apart. Every other picker in the app reads the collection shape
            // the rest of the API returns, so serve that too.
            'data' => array_merge(...array_values($groups)),
            ...$groups,
        ]);
    }

    /**
     * @return array<int, PresetEntity>
     */
    private function listSystemTemplates(
        object $params,
    ): array {
        $cmd = new ListPresetsCommand();
        $cmd->status = Status::ACTIVE;
        $cmd->setScope(Scope::SYSTEM);
        $this->applyFilters($cmd, $params);

        return $this->filterDisplayableTemplates(
            iterator_to_array($this->dispatcher->dispatch($cmd), false)
        );
    }

    /**
     * @return array<int, PresetEntity>
     */
    private function listOwnedTemplates(
        WorkspaceEntity $workspace,
        UserEntity $user,
        object $params,
    ): array {
        $cmd = new ListPresetsCommand();
        $cmd->status = Status::ACTIVE;
        $cmd->workspace = $workspace;
        $cmd->user = $user;
        $this->applyFilters($cmd, $params);

        return $this->filterDisplayableTemplates(
            iterator_to_array($this->dispatcher->dispatch($cmd), false)
        );
    }

    /**
     * @return array<int, PresetEntity>
     */
    private function listWorkspaceTemplates(
        WorkspaceEntity $workspace,
        UserEntity $user,
        object $params,
    ): array {
        $cmd = new ListPresetsCommand();
        $cmd->status = Status::ACTIVE;
        $cmd->workspace = $workspace;
        $cmd->user = $user;
        $cmd->sharedWithWorkspace = true;
        $this->applyFilters($cmd, $params);

        return $this->filterDisplayableTemplates(
            iterator_to_array($this->dispatcher->dispatch($cmd), false)
        );
    }

    private function applyFilters(ListPresetsCommand $cmd, object $params): void
    {
        if (property_exists($params, 'query') && $params->query) {
            $cmd->query = $params->query;
        }

        if (property_exists($params, 'category') && $params->category) {
            $cmd->category = new Id($params->category);
        }

        if (property_exists($params, 'sort') && $params->sort) {
            $sort = explode(':', (string) $params->sort);
            $cmd->setOrderBy($sort[0], $sort[1] ?? 'asc');
        }

        $cmd->setLimit($this->limitOf($params));
    }

    /**
     * The library shows every template it can, so the default stays unbounded.
     * A picker asking for a page used to be served the whole catalogue
     * regardless; its `limit` is honoured now.
     */
    private function limitOf(object $params): int
    {
        if (!property_exists($params, 'limit') || !is_numeric($params->limit)) {
            return MaxResults::MAX;
        }

        return max(1, min((int) $params->limit, MaxResults::MAX));
    }

    /**
     * @param array<int, PresetEntity> $items
     * @return array<int, PresetEntity>
     */
    private function filterDisplayableTemplates(array $items): array
    {
        return array_values(array_filter(
            $items,
            fn(PresetEntity $preset): bool => $this->isDisplayableTemplate($preset)
        ));
    }

    private function isDisplayableTemplate(PresetEntity $preset): bool
    {
        // PromptKit's templates are written ones. The Studios' styles and the Image and Video templates (V5) share the
        // table and were listed here too (06/10).
        return $preset->getType() === Type::COMPLETION
            && trim($preset->getTitle()->value) !== ''
            && trim((string) $preset->getTemplate()->value) !== '';
    }
}
