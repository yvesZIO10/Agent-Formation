<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Application\ConversationDocuments;
use Conversation\Application\DocumentChanged;
use Conversation\Domain\Entities\ConversationDocumentVersionEntity;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * A document of the thread, for the canvas: a version with its text and the
 * list of every version (GET), or a new version saved from the editor (PUT,
 * from the version it was opened on: 409 if another came meanwhile).
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/documents/[uuid:did]', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/documents/[uuid:did]', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/documents/[uuid:did]', method: RequestMethod::DELETE)]
class ConversationDocumentRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private ConversationDocuments $documents,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $conversation = $this->conversation($this->em, $request, $this->workspace($this->ac, $request));
        $document = $this->documents->find($conversation, (string) $request->getAttribute('did'))
            ?? throw new NotFoundException(param: 'did');

        if ($request->getMethod() === RequestMethod::DELETE->value) {
            $this->documents->delete($document);

            return new EmptyResponse();
        }

        if ($request->getMethod() === RequestMethod::PUT->value) {
            $body = json_decode((string) json_encode($request->getParsedBody()), true);
            $body = is_array($body) ? $body : [];
            try {
                // The layout alone: shown as a page or as slides, no new version.
                if (array_key_exists('layout', $body) && !array_key_exists('content', $body)) {
                    $this->documents->lay($document, is_string($body['layout']) ? $body['layout'] : '');
                    $version = $this->documents->version($document) ?? throw new NotFoundException(param: 'version');
                } else {
                    $version = $this->documents->write(
                        $document,
                        is_string($body['content'] ?? null) ? $body['content'] : '',
                        ConversationDocumentVersionEntity::SOURCE_EDITOR,
                        (int) ($body['base'] ?? 0),
                    );
                }
            } catch (DocumentChanged $changed) {
                throw new HttpException(message: $changed->getMessage(), statusCode: StatusCode::CONFLICT, errorCode: 'document_changed');
            } catch (InvalidArgumentException $invalid) {
                throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_document');
            }
        } else {
            $wanted = $request->getQueryParams()['version'] ?? null;
            $version = $this->documents->version($document, is_numeric($wanted) ? (int) $wanted : null)
                ?? throw new NotFoundException(param: 'version');
        }

        return new JsonResponse(['data' => ConversationDocuments::view($version) + [
            'versions' => array_map(static fn(ConversationDocumentVersionEntity $v): array => [
                'number' => $v->getNumber(),
                'source' => $v->getSource(),
                'created_at' => $v->getCreatedAt()->format(DateTimeInterface::ATOM),
            ], $this->documents->versions($document)),
        ]]);
    }
}
