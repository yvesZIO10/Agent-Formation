<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\FilmStyles;
use Agent\Infrastructure\MediaStore;
use Conversation\Application\StyleLibrary;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Serves the curated Style DNA reference gallery to the creator Inspiration page
 * so creators can preview motion aesthetics and inject any style into their own brief.
 */
#[Route(path: '/[uuid:id]/style-references', method: RequestMethod::GET)]
class StyleReferencesRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private StyleLibrary $styles,
        private FilmStyles $films,
        private MediaStore $store,
        private \Doctrine\ORM\EntityManagerInterface $em,
        private \Billing\Application\Services\CreditEstimator $estimator,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);

        $previews = [];
        if (($request->getQueryParams()['previews'] ?? '') === '1') {
            // One ready example per style, scoped to the creator's non-archived library.
            $ids = $this->em->getConnection()->fetchFirstColumn(<<<'SQL'
                WITH latest AS (
                    SELECT m.id, m.created_at, m.narration->>'$.film.style' AS style,
                        m.output->>'$.mp4' AS mp4,
                        ROW_NUMBER() OVER (PARTITION BY m.training_request_id ORDER BY m.created_at DESC, m.id DESC) AS revision_no
                    FROM media_asset m
                    LEFT JOIN tutorial t ON t.training_request_id=m.training_request_id AND t.workspace_id=m.workspace_id
                    WHERE m.workspace_id=UUID_TO_BIN(?) AND m.status='ready' AND m.review_status IS NULL AND t.archived_at IS NULL
                ), examples AS (
                    SELECT id, ROW_NUMBER() OVER (PARTITION BY style ORDER BY created_at DESC, id DESC) AS example_no
                    FROM latest WHERE revision_no=1 AND style IS NOT NULL AND mp4='film.mp4'
                )
                SELECT BIN_TO_UUID(id) FROM examples WHERE example_no=1
                SQL, [(string) $workspace->getId()]);
            foreach ($ids as $id) {
                $asset = $this->em->find(\Agent\Domain\Entities\MediaAssetEntity::class, new \Shared\Domain\ValueObjects\Id($id));
                if (!$asset || !$asset->getWorkspace()->getId()->equals($workspace->getId())) {
                    continue;
                }
                $style = $asset->getNarration()['film']['style'] ?? null;
                if (is_string($style) && $style !== '') {
                    $previews[$style] = $this->store->getUrl($asset->prefix() . 'hls/film.mp4', 1800);
                }
            }
        }
        return new JsonResponse([
            'film_previews' => (object) $previews,
            'data' => $this->styles->all(),
            'categories' => $this->styles->categories(),
            // The styles of the film studio (make_film), with their poster in public/images/film-styles/.
            'film_estimates' => array_map(fn(int $seconds): array => [
                'seconds' => $seconds,
                'credits' => $this->estimator->forToolCall($workspace, 'make_film', ['duration_sec' => $seconds])['estimated_credits'] ?? null,
            ], [15, 30, 60]),
            'film_styles' => $this->films->all(),
            // The styles this company made with the studio and kept, before those of the library.
            'company_film_styles' => array_map(fn(array $s): array => [
                'slug' => $s['slug'],
                'name' => $s['name'],
                'base' => $s['base'],
                'poster_url' => $s['poster'] === null ? null : $this->store->getUrl($s['poster'], 3600),
            ], $this->films->ofCompany($workspace)),
        ]);
    }
}
