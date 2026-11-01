<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\EditorDocumentRevisionEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\EditorDocumentRevisionResource;
use Presentation\Resources\Api\UserResource;
use Presentation\Resources\DateTimeResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

/**
 * The document's activity (e20): its versions, the latest first, each with
 * the blocks it touched against the one before; and, for a page a Routine
 * wrote, that Routine's run.
 */
#[Route(path: '/[uuid:id]/revisions', method: RequestMethod::GET)]
final class ListEditorRevisionsRequestHandler extends EditorApi implements RequestHandlerInterface
{
    private const LIMIT = 50;

    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private EntityManagerInterface $em
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $document = $this->document(
            $request,
            $this->dispatcher,
            $this->accessControl,
            Permission::LIBRARY_ITEM_READ
        );

        // Older versions page by page, « Load more » (r29): they stopped at 50.
        $offset = max(0, (int) ($request->getQueryParams()['offset'] ?? 0));

        // One more than shown: the oldest shown is compared with it.
        $revisions = $this->em->getRepository(EditorDocumentRevisionEntity::class)
            ->createQueryBuilder('r')
            ->where('r.document = :document')
            ->setParameter('document', $document->getId()->getValue()->getBytes(), \Doctrine\DBAL\Types\Types::BINARY)
            ->orderBy('r.createdAt', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults(self::LIMIT + 1)
            ->getQuery()
            ->getResult();

        $data = [];
        foreach (array_slice($revisions, 0, self::LIMIT) as $index => $revision) {
            $previous = $revisions[$index + 1] ?? null;
            $changes = self::changes(
                $previous instanceof EditorDocumentRevisionEntity ? $previous->getEditorValue()['blocks'] ?? [] : [],
                $revision->getEditorValue()['blocks'] ?? []
            );

            // A save that changed nothing (a version bump) is not activity.
            if (
                $previous instanceof EditorDocumentRevisionEntity
                && array_sum($changes) === 0
                && $previous->getTitle() === $revision->getTitle()
            ) {
                continue;
            }

            $data[] = [
                ...(new EditorDocumentRevisionResource($revision))->jsonSerialize(),
                'changes' => $changes,
            ];
        }

        return new JsonResponse([
            'data' => $data,
            'next_offset' => count($revisions) > self::LIMIT ? $offset + self::LIMIT : null,
            'routine' => $this->routine($document),
        ]);
    }

    /**
     * The blocks added, removed and changed from one version to the next, by their ids.
     *
     * @return array{added:int,removed:int,changed:int}
     */
    public static function changes(array $before, array $after): array
    {
        $key = static fn (mixed $block, int $index): string => is_array($block) && isset($block['id']) ? (string) $block['id'] : '#' . $index;
        $old = [];
        foreach (array_values($before) as $index => $block) {
            $old[$key($block, $index)] = $block;
        }

        $added = 0;
        $changed = 0;
        $kept = [];
        foreach (array_values($after) as $index => $block) {
            $id = $key($block, $index);
            $kept[$id] = true;
            if (!array_key_exists($id, $old)) {
                $added++;
            } elseif (($old[$id]['type'] ?? null) !== ($block['type'] ?? null) || ($old[$id]['data'] ?? null) != ($block['data'] ?? null)) {
                $changed++;
            }
        }

        return ['added' => $added, 'removed' => count(array_diff_key($old, $kept)), 'changed' => $changed];
    }

    /** A page a Routine wrote: for whom it ran, and when. */
    private function routine(DocumentEntity $document): ?array
    {
        if (!$document->getMeta('agent_mission_id')) {
            return null;
        }

        return [
            'user' => new UserResource($document->getUser()),
            'created_at' => new DateTimeResource($document->getCreatedAt()),
        ];
    }
}
