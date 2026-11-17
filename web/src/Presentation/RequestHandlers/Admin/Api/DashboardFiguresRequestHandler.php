<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Learning\Application\PlatformFigures;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The figures of the platform and of each company, for the super-admin (lot 6, palier 7, PR 1): the courses, the
 * active learners, the courses finished, the sales of the market place.
 */
#[Route(path: '/dashboard/figures', method: RequestMethod::GET)]
#[Route(path: '/dashboard/figures/[uuid:id]', method: RequestMethod::GET)]
class DashboardFiguresRequestHandler extends AdminApi implements RequestHandlerInterface
{
    public function __construct(private PlatformFigures $figures)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = $request->getAttribute('id');
        if ($id !== null) {
            $one = $this->figures->companies((string) $id)[0] ?? throw new NotFoundException(param: 'id');

            return new JsonResponse(['data' => $one], headers: ['Cache-Control' => 'no-store']);
        }

        return new JsonResponse(['data' => [
            'platform' => $this->figures->platform(),
            'companies' => $this->figures->companies(),
            'active_days' => PlatformFigures::ACTIVE_DAYS,
        ]], headers: ['Cache-Control' => 'no-store']);
    }
}
