<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Category\Application\Commands\ListCategoriesCommand;
use Category\Domain\Entities\CategoryEntity;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Preset\Domain\Repositories\PresetRepositoryInterface;
use Preset\Domain\ValueObjects\Status;
use Preset\Domain\ValueObjects\Type;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Preset\Application\Services\PromptKitPlanService;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/presets', method: RequestMethod::GET)]
class ListPresetsRequestHandler extends AppView implements
    RequestHandlerInterface
{
    public function __construct(
        private PromptKitPlanService $plans,
        private PresetRepositoryInterface $presets,
        private Dispatcher $dispatcher,

        #[Inject('option.features.writer.is_enabled')]
        private bool $isEnabled = false
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        // The library used to open on an empty page for a plan without
        // PromptKit; the other three PromptKit views already redirect.
        if (!$this->isEnabled || !$this->plans->isEnabled($workspace)) {
            return new RedirectResponse('/app');
        }

        /** @var WorkspaceEntity $ws */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        return new ViewResponse(
            '/templates/app/presets.twig',
            ['categories' => $this->categories($ws)]
        );
    }

    /**
     * The categories the templates on this page are filed under.
     *
     * Categories are shared with connectors and anything else that is filed,
     * so the filter offers only those holding a template this workspace can
     * see -- never "Code" with nothing in it.
     *
     * @return list<array{value:string,label:string}>
     */
    private function categories(WorkspaceEntity $ws): array
    {
        $presets = $this->presets
            ->filterByStatus(Status::from(1))
            ->filterByType(Type::COMPLETION);

        $allowed = $ws->getSubscription()?->getPlan()->getConfig()->presets;

        if ($allowed === []) {
            return [];
        }

        if ($allowed !== null) {
            $presets = $presets->filterById(array_map(
                fn(string|Id $id) => is_string($id) ? new Id($id) : $id,
                $allowed
            ));
        }

        $used = array_flip(array_map(
            fn(Id $id) => $id->getValue()->toString(),
            $presets->categoryIds()
        ));

        if (!$used) {
            return [];
        }

        $cmd = new ListCategoriesCommand();
        $cmd->setOrderBy('title', 'asc');

        $categories = [];

        /** @var CategoryEntity $category */
        foreach ($this->dispatcher->dispatch($cmd) as $category) {
            $id = $category->getId()->getValue()->toString();

            if (isset($used[$id])) {
                $categories[] = [
                    'value' => $id,
                    'label' => $category->getTitle()->value,
                ];
            }
        }

        return $categories;
    }
}
