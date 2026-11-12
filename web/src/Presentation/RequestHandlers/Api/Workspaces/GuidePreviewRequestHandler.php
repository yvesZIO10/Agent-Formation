<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\GuidePages;
use Agent\Application\RenderLinks;
use Agent\Infrastructure\MediaStore;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Application\Catalogue;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\RenderRequestHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The very page the worker renders, shown in the canvas and the back office
 * (retours d'essai du 10/11): what the creator sees is what is printed. For
 * the people who ask for tutorials only, inside this application's frames.
 */
#[Route(path: '/[uuid:id]/media/[uuid:mid]/preview/[:page]', method: RequestMethod::GET)]
class GuidePreviewRequestHandler extends MediaApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Catalogue $catalogue,
        private EntityManagerInterface $em,
        private GuidePages $pages,
        private MediaStore $store,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $asset = $this->asset($this->ac, $this->em, $request, catalogue: $this->catalogue);
        $page = (string) $request->getAttribute('page');
        if (preg_match(RenderLinks::PAGE, $page) !== 1) {
            throw new NotFoundException(param: 'page');
        }

        return RenderRequestHandler::html($this->pages->render($asset, $page, inside: false), $this->store->getUrl($asset->prefix() . 'hls/x', 60), "'self'");
    }
}
