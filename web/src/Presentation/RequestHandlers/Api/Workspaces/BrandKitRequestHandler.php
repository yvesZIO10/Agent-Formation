<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Infrastructure\MediaStore;
use Billing\Application\Services\PlanEntitlements;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Response;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Workspace\Application\BrandKitExtractor;

/**
 * Workspace Brand Kit API:
 * - GET    /[uuid:id]/brand-kit                → read full normalized Brand Kit
 * - PATCH  /[uuid:id]/brand-kit                → save manual edits
 * - POST   /[uuid:id]/brand-kit/extract        → extract from website URL (JSON) or PDF/DOCX/MD guidelines (multipart)
 * - POST   /[uuid:id]/brand-kit/assets         → upload logo or brand asset image into MediaStore
 * - GET    /[uuid:id]/brand-kit/assets/[*:key] → stream stored Brand Kit image
 */
#[Route(path: '/[uuid:id]/brand-kit', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/brand-kit', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/brand-kit/extract', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/brand-kit/assets', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/brand-kit/assets/[*:key]', method: RequestMethod::GET)]
class BrandKitRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    private const MAX_DOC_BYTES = 25 * 1024 * 1024;
    private const MAX_IMG_BYTES = 10 * 1024 * 1024;
    private const ALLOWED_IMG_MIMES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/svg+xml' => 'svg',
    ];

    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private BrandKitExtractor $extractor,
        private MediaStore $store,
        private ?PlanEntitlements $entitlements = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->user($request);
        $wsId = (string) $request->getAttribute('id');
        $path = $request->getUri()->getPath();
        $method = $request->getMethod();

        if ($method === RequestMethod::GET->value && str_contains($path, '/brand-kit/assets/')) {
            // Allow workspace members to load embedded Brand Kit logo/media inside shared slides & SOPs.
            $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $wsId);

            return $this->streamAsset($workspace, (string) $request->getAttribute('key'));
        }

        if ($method === RequestMethod::GET->value) {
            // Creators read Brand Kit to apply it to Slides & Visuals; Admin/Owner manage it.
            $workspace = $this->ac->getGrantedWorkspace(Permission::TEAM_READ, $user, $wsId);
            $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_BRAND_KIT);

            return new JsonResponse(['data' => BrandKitExtractor::normalize($workspace->getBrandKit(), $workspace)]);
        }

        // Modifying company-wide Brand Kit, extracting guidelines, or uploading brand assets is strictly Admin/Owner.
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $wsId);
        $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_BRAND_KIT);

        if ($method === RequestMethod::PATCH->value) {
            $body = json_decode(json_encode($request->getParsedBody() ?? [], JSON_THROW_ON_ERROR), true);
            if (!is_array($body)) {
                throw new ValidationException('Données du Brand Kit invalides.');
            }
            $body['updated_at'] = (new DateTimeImmutable())->format(DATE_ATOM);
            $normalized = BrandKitExtractor::normalize($body, $workspace);
            $workspace->setBrandKit($normalized);
            $this->em->flush();

            return new JsonResponse(['data' => $normalized]);
        }

        if ($method === RequestMethod::POST->value && str_ends_with($path, '/brand-kit/extract')) {
            $this->ensureSubscribed($workspace);

            return $this->handleExtract($request, $workspace);
        }

        if ($method === RequestMethod::POST->value && str_ends_with($path, '/brand-kit/assets')) {
            return $this->handleUploadAsset($request, $workspace);
        }

        throw new NotFoundException();
    }

    private function handleExtract(ServerRequestInterface $request, \Workspace\Domain\Entities\WorkspaceEntity $workspace): ResponseInterface
    {
        $uploaded = $request->getUploadedFiles()['file'] ?? null;
        if ($uploaded instanceof UploadedFileInterface && $uploaded->getError() === UPLOAD_ERR_OK) {
            if (($uploaded->getSize() ?? 0) > self::MAX_DOC_BYTES) {
                throw new ValidationException('Le document dépasse 25 Mo.', 'file');
            }
            $bytes = (string) $uploaded->getStream();
            if ($bytes === '' || strlen($bytes) > self::MAX_DOC_BYTES) {
                throw new ValidationException('Le document est vide ou trop volumineux.', 'file');
            }
            $filename = basename(str_replace('\\', '/', trim((string) $uploaded->getClientFilename()))) ?: 'charte-graphique.pdf';
            try {
                $kit = $this->extractor->extractFromDocument($workspace, $filename, $bytes, ($request->getQueryParams()['preview'] ?? '') === '1');
            } catch (RuntimeException $e) {
                throw new ValidationException($e->getMessage(), 'file');
            }
            $this->em->flush();

            return new JsonResponse(['data' => $kit], StatusCode::OK);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $url = trim((string) ($body['url'] ?? ''));
        if ($url === '') {
            throw new ValidationException('Indiquez l\'URL d\'un site web ou importez un PDF de charte graphique.', 'url');
        }
        try {
            $kit = $this->extractor->extractFromWebsite($workspace, $url, ($request->getQueryParams()['preview'] ?? '') === '1');
        } catch (RuntimeException $e) {
            throw new ValidationException($e->getMessage(), 'url');
        }
        $this->em->flush();

        return new JsonResponse(['data' => $kit], StatusCode::OK);
    }

    private function handleUploadAsset(ServerRequestInterface $request, \Workspace\Domain\Entities\WorkspaceEntity $workspace): ResponseInterface
    {
        $file = $request->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            throw new ValidationException('Un fichier image est attendu.', 'file');
        }
        if (($file->getSize() ?? 0) > self::MAX_IMG_BYTES) {
            throw new ValidationException('L\'image dépasse 10 Mo.', 'file');
        }
        $bytes = (string) $file->getStream();
        if ($bytes === '' || strlen($bytes) > self::MAX_IMG_BYTES) {
            throw new ValidationException('Fichier image vide ou trop volumineux.', 'file');
        }
        // The type is read from the bytes, never taken from the browser. An SVG
        // without its XML header may be read as XML or text: the <svg tag decides.
        $mime = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes));
        if (
            !isset(self::ALLOWED_IMG_MIMES[$mime])
            && in_array($mime, ['text/xml', 'application/xml', 'text/plain', 'image/svg'], true)
            && stripos($bytes, '<svg') !== false
        ) {
            $mime = 'image/svg+xml';
        }
        if ($mime === '' || !isset(self::ALLOWED_IMG_MIMES[$mime])) {
            throw new ValidationException('Formats acceptés : PNG, JPG, WebP, GIF ou SVG.', 'file');
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $category = strtolower(trim((string) ($body['category'] ?? 'photography')));
        if (!in_array($category, ['logos', 'photography', 'backgrounds', 'illustrations', 'product'], true)) {
            $category = 'photography';
        }
        $name = basename(str_replace('\\', '/', trim((string) ($body['name'] ?? $file->getClientFilename() ?? 'asset')))) ?: 'asset';

        $ext = self::ALLOWED_IMG_MIMES[$mime];
        $assetId = Uuid::uuid7()->toString();
        $objectName = $assetId . '.' . $ext;
        $storageKey = 'workspaces/' . (string) $workspace->getId() . '/brand-kit/' . $objectName;

        $this->store->put($storageKey, $bytes, $mime);
        $url = '/api/workspaces/' . (string) $workspace->getId() . '/brand-kit/assets/' . $objectName;

        $kit = BrandKitExtractor::normalize($workspace->getBrandKit(), $workspace);
        if ($category === 'logos') {
            $kit['logos'][] = [
                'id' => $assetId,
                'name' => mb_substr($name, 0, 120),
                'url' => $url,
                'variant' => 'uploaded',
            ];
        } else {
            $kit['assets'][$category][] = [
                'id' => $assetId,
                'name' => mb_substr($name, 0, 120),
                'url' => $url,
            ];
        }
        $kit['updated_at'] = (new DateTimeImmutable())->format(DATE_ATOM);
        $kit = BrandKitExtractor::normalize($kit, $workspace);
        $workspace->setBrandKit($kit);
        $this->em->flush();

        return new JsonResponse(['data' => $kit, 'asset' => ['id' => $assetId, 'name' => $name, 'url' => $url]], StatusCode::CREATED);
    }

    private function streamAsset(\Workspace\Domain\Entities\WorkspaceEntity $workspace, string $rawKey): ResponseInterface
    {
        $clean = basename(trim($rawKey));
        if ($clean === '' || preg_match('/\A[a-zA-Z0-9._-]+\z/', $clean) !== 1) {
            throw new NotFoundException();
        }
        $storageKey = 'workspaces/' . (string) $workspace->getId() . '/brand-kit/' . $clean;
        $streamed = $this->store->stream($storageKey);
        if ($streamed === null) {
            throw new NotFoundException();
        }

        $ext = strtolower(pathinfo($clean, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'svg' => 'image/svg+xml',
            default => 'image/png',
        };

        return (new Response($streamed['body'], StatusCode::OK->value))
            ->withHeader('Content-Type', $mime)
            ->withHeader('Content-Length', (string) $streamed['length'])
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "default-src 'none'; img-src 'self' data:; sandbox")
            ->withHeader('Cache-Control', 'private, max-age=3600');
    }
}
