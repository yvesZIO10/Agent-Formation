<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\CompositionResource;
use Presentation\Services\BrainstormChatContext;
use Presentation\Services\CompositionViewLoader;
use Presentation\Response\RedirectResponse;
use Workspace\Domain\Entities\WorkspaceEntity;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

#[Route(path: '/composer/[uuid:id]?', method: RequestMethod::GET)]
class ComposerView extends AppView implements
    RequestHandlerInterface
{
    public function __construct(
        private CompositionViewLoader $compositions,
        private BrainstormChatContext $brainstorm,
        #[Inject('option.features.composer.is_enabled')]
        private bool $isEnabled = false
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isEnabled) {
            return new RedirectResponse('/app');
        }

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $resourceId = $request->getAttribute('id');
        $data = [];

        if ($resourceId) {
            $composition = $this->compositions->findReadable(
                $resourceId,
                $user
            );
            if (!$composition) {
                return new RedirectResponse('/app/composer');
            }

            $data['composition'] = new CompositionResource($composition);
        }

        $data += $this->brainstorm->forModule(
            'composer',
            __('Music brainstorm'),
            $request->getAttribute(WorkspaceEntity::class)
        );

        return new ViewResponse(
            '/templates/app/composer.twig',
            $data
        );
    }
}
