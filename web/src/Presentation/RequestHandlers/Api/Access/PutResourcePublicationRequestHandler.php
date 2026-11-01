<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Access;

use Access\Application\Services\ResourcePublisherRegistry;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Infrastructure\AccessResourceResolver;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Services\PublicationExpiryParser;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Turns a resource's public link on or off, whatever module owns it.
 *
 * The per-module endpoints stay and are welcome to keep serving their own
 * screens; both routes go through the same publisher, so there is one
 * behaviour rather than two implementations free to drift.
 */
#[Route(path: '/[:resource_type]/[uuid:resource_id]/publication', method: RequestMethod::PUT)]
#[Route(path: '/[:resource_type]/[uuid:resource_id]/publication', method: RequestMethod::DELETE)]
final class PutResourcePublicationRequestHandler extends AccessApi implements RequestHandlerInterface
{
    public function __construct(
        private AccessResourceResolver $resolver,
        private AccessResourceDescriptorFactory $descriptors,
        private AccessDecisionService $access,
        private ResourcePublisherRegistry $publishers,
        private EntityManagerInterface $entityManager,
        private PublicationExpiryParser $expiryParser,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        [, $resource, $type] = $this->accessContext(
            $request,
            $this->resolver,
            $this->descriptors,
            $this->access,
            AccessCapability::PUBLISH,
        );

        $publisher = $this->publishers->for($type)
            ?? throw new HttpException(
                'This resource cannot be shared by link.',
                StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'publication_unsupported',
            );

        $publication = strtoupper($request->getMethod()) === 'DELETE'
            ? $publisher->unpublish($resource)
            : $publisher->publish($resource, $this->expiryParser->parse($request));

        $this->entityManager->flush();

        return new JsonResponse([
            'object' => 'resource_publication',
            'enabled' => $publication->enabled,
            'path' => $publication->path,
            'expires_at' => $publication->expiresAt?->getTimestamp(),
        ]);
    }
}
