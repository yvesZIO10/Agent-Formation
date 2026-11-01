<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** The e-mail's « Stop receiving these alerts » (trou n°9): one confirmation, then the person is out. */
#[Route(path: '/alerts/stop', method: RequestMethod::GET)]
class AlertStopView extends AppView implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $params = $request->getQueryParams();

        return new ViewResponse('/templates/app/alert-stop.twig', [
            'target' => isset($params['routine'])
                ? ['routine' => (string) $params['routine']]
                : ['watch' => (string) ($params['watch'] ?? '')],
        ]);
    }
}
