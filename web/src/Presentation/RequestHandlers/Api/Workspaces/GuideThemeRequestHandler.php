<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\CompanyLogos;
use Agent\Application\GuidePages;
use Agent\Application\GuideTheme;
use Agent\Domain\Entities\MediaAssetEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\RequestHandlers\RenderRequestHandler;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

/**
 * The style of the company's guides (decided on 10/11: one per company):
 * read by its members, set by those who manage it, previewed on a sample
 * screen before it is saved. A new style renders its guides again.
 */
#[Route(path: '/[uuid:id]/guide-theme', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/guide-theme', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/guide-theme/preview', method: RequestMethod::GET)]
class GuideThemeRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private CompanyLogos $logos,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $method = $request->getMethod();
        $workspace = $this->ac->getGrantedWorkspace($method === 'GET' ? Permission::WORKSPACE_READ : Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));

        if (str_ends_with($request->getUri()->getPath(), '/preview')) {
            // The theme being chosen, not yet saved, on a sample screen: what the guides will look like.
            try {
                $theme = GuideTheme::valid(json_decode((string) ($request->getQueryParams()['theme'] ?? '{}'), true));
            } catch (InvalidArgumentException) {
                $theme = GuideTheme::of($workspace);
            }
            $sample = 'data:image/svg+xml;base64,' . base64_encode(self::SAMPLE);
            $doc = [
                'title' => 'Aperçu', 'company' => $workspace->getName()->value, 'date' => '', 'logo' => null, 'introduction' => '', 'conclusion' => '',
                'theme' => GuideTheme::css($theme, $this->logos->colors($workspace)),
                'steps' => [1 => ['number' => 1, 'title' => '', 'comment' => '', 'image' => $sample, 'before' => null, 'after' => null, 'point' => [0.625, 0.113], 'layout' => ['kind' => 'zoom']]],
            ];

            return RenderRequestHandler::html(GuidePages::template('step', ['doc' => $doc, 'number' => 1, 'empty' => false]), 'data:', "'self'");
        }

        if ($method === 'PUT') {
            $payload = json_decode((string) $request->getBody(), true);
            try {
                $theme = GuideTheme::valid(is_array($payload) ? ($payload['theme'] ?? $payload) : null);
            } catch (InvalidArgumentException $e) {
                throw new ValidationException($e->getMessage(), 'theme');
            }
            $workspace->setGuideTheme($theme);
            // Its guides follow: each one already rendered is rendered again.
            foreach ($this->em->getRepository(MediaAssetEntity::class)->findBy(['workspace' => $workspace, 'status' => MediaAssetEntity::READY]) as $asset) {
                if ($asset->getRender() !== null) {
                    $asset->queueRender();
                }
            }
            $this->em->flush();
            $this->audit->recordBestEffort('workspace.guide_theme.updated', 'success', 'user', (string) $user->getId(), 'workspace', (string) $workspace->getId(), (string) $workspace->getId());
        }

        return new JsonResponse([
            'theme' => GuideTheme::of($workspace),
            'logo_colors' => $this->logos->colors($workspace),
            'gradients' => GuideTheme::GRADIENTS,
        ]);
    }

    /** A screen of nothing in particular, for the preview: a window, a ribbon, a page, a button. */
    private const SAMPLE = '<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="900" viewBox="0 0 1600 900">'
        . '<rect width="1600" height="900" fill="#f3f3f3"/><rect width="1600" height="54" fill="#ffffff"/>'
        . '<circle cx="30" cy="27" r="7" fill="#ff5f57"/><circle cx="54" cy="27" r="7" fill="#febc2e"/><circle cx="78" cy="27" r="7" fill="#28c840"/>'
        . '<rect y="54" width="1600" height="96" fill="#fafafa"/><rect x="40" y="80" width="90" height="44" rx="8" fill="#e6e6e6"/>'
        . '<rect x="150" y="80" width="90" height="44" rx="8" fill="#e6e6e6"/><rect x="900" y="80" width="200" height="44" rx="10" fill="#1d4b3e"/>'
        . '<rect x="420" y="190" width="760" height="680" fill="#ffffff"/><rect x="500" y="260" width="420" height="26" rx="6" fill="#d9d9d9"/>'
        . '<rect x="500" y="310" width="600" height="14" rx="6" fill="#ececec"/><rect x="500" y="340" width="560" height="14" rx="6" fill="#ececec"/>'
        . '<rect x="500" y="370" width="580" height="14" rx="6" fill="#ececec"/></svg>';
}
