<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Mcp\Application\Commands\ReadConnectorCommand;
use Mcp\Application\Services\ConnectorSecrets;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Exceptions\ConnectorNotFoundException;
use Presentation\Resources\Admin\Api\ConnectorResource;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Crypto\EncrypterInterface;

/**
 * Add a connector to the catalogue, or edit any connector -- including one
 * a workspace added itself.
 */
#[Route(path: '/connectors/[uuid:id]', method: RequestMethod::GET)]
#[Route(path: '/connectors/new', method: RequestMethod::GET)]
class ConnectorView extends AbstractAdminViewRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private EncrypterInterface $encrypter,
        private ConnectorSecrets $secrets,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = $request->getAttribute('id');
        $data = ['encryption_available' => $this->encrypter->isAvailable()];

        if ($id) {
            try {
                /** @var ConnectorEntity $connector */
                $connector = $this->dispatcher->dispatch(new ReadConnectorCommand($id));
            } catch (ConnectorNotFoundException) {
                return new RedirectResponse('/admin/connectors');
            }

            $data['connector'] = new ConnectorResource(
                $connector,
                ['workspace'],
                env('ENVIRONMENT') == 'demo' ? null : $this->secrets->reveal($connector)
            );
        }

        return new ViewResponse('/templates/admin/connector.twig', $data);
    }
}
