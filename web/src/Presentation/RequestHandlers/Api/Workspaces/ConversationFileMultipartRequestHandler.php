<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Infrastructure\MediaStore;
use Billing\Application\Services\QuotaService;
use Billing\Domain\ValueObjects\Quota;
use Conversation\Application\ConversationAttachments;
use Conversation\Application\ConversationTurns;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use finfo;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Chunked multipart upload for large chat attachments (videos up to 2 GB).
 * Browser uploads 8 MB pieces directly to PHP -> MediaStore (S3/MinIO), avoiding CORS
 * and bypassing the 100 MB nginx single-request body ceiling cleanly.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/files/multipart', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/files/multipart/[:token]/parts/[i:part]', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/files/multipart/[:token]/complete', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/files/multipart/[:token]', method: RequestMethod::DELETE)]
class ConversationFileMultipartRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    private const BLOCKED_EXTENSIONS = [
        'exe', 'msi', 'bat', 'cmd', 'com', 'scr', 'pif', 'ps1', 'vbs', 'vbe', 'js', 'jse', 'wsf', 'wsh', 'hta', 'jar', 'lnk', 'dll', 'sh', 'app', 'apk', 'dmg',
    ];
    private const BLOCKED_MIMES = [
        'application/x-dosexec', 'application/x-msdownload', 'application/x-executable', 'application/x-sharedlib', 'application/x-mach-binary', 'text/x-shellscript', 'application/x-msi',
    ];

    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private ConversationAttachments $attachments,
        private MediaStore $mediaStore,
        private QuotaService $quotas,
        #[Inject('config.dirs.cache')]
        private string $cacheDir,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $conversation = $this->conversation($this->em, $request, $workspace);
        $this->ensureSubscribed($workspace);

        if (!$this->mediaStore->isConfigured()) {
            throw new UnprocessableEntityException('Le stockage des fichiers volumineux n’est pas configuré.');
        }

        $method = $request->getMethod();
        $token = $request->getAttribute('token');
        $part = $request->getAttribute('part');

        if ($method === RequestMethod::POST->value && $token === null) {
            return $this->start($request, $workspace, $conversation);
        }

        if (!is_string($token) || preg_match('/\A[a-f0-9]{32}\z/', $token) !== 1) {
            throw new NotFoundException(param: 'token');
        }

        $session = $this->loadSession($token, (string) $workspace->getId(), (string) $conversation->getId());

        if ($method === RequestMethod::DELETE->value) {
            $this->abortSession($token, $session, $workspace);

            return new EmptyResponse();
        }

        if ($method === RequestMethod::PUT->value && $part !== null) {
            return $this->uploadPart($request, $token, $session, (int) $part);
        }

        return $this->complete($token, $session, $workspace, $conversation);
    }

    private function start(
        ServerRequestInterface $request,
        \Workspace\Domain\Entities\WorkspaceEntity $workspace,
        \Conversation\Domain\Entities\ConversationEntity $conversation,
    ): ResponseInterface {
        $body = (array) ($request->getParsedBody() ?? []);
        $name = basename(str_replace('\\', '/', trim((string) ($body['name'] ?? '')))) ?: 'video.mp4';
        $size = isset($body['size']) && is_numeric($body['size']) ? (int) $body['size'] : 0;
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if (in_array($ext, self::BLOCKED_EXTENSIONS, true)) {
            throw new ValidationException('Ce type de fichier n’est pas autorisé.', 'name');
        }
        if ($size < 1 || $size > ConversationAttachments::MULTIPART_MAX_BYTES) {
            throw new ValidationException('Le fichier doit faire entre 1 octet et 2 Go.', 'size');
        }

        if (!$this->quotas->consume($workspace, Quota::STORAGE_BYTES, $size)) {
            throw new UnprocessableEntityException('L’espace de stockage de l’entreprise est plein.');
        }

        $token = bin2hex(random_bytes(16));
        $objectKey = sprintf(
            'conversations/%s/%s/%s%s',
            $workspace->getId(),
            $conversation->getId(),
            $token,
            preg_match('/^[a-z0-9]{1,8}$/', $ext) === 1 ? '.' . $ext : '',
        );

        try {
            $uploadId = $this->mediaStore->createUpload($objectKey, 'application/octet-stream');
        } catch (Throwable $e) {
            $this->quotas->release($workspace, Quota::STORAGE_BYTES, $size);
            throw $e;
        }

        $partBytes = ConversationAttachments::MULTIPART_PART_BYTES;
        $partsCount = (int) ceil($size / $partBytes);

        $session = [
            'token' => $token,
            'workspace_id' => (string) $workspace->getId(),
            'conversation_id' => (string) $conversation->getId(),
            'key' => $objectKey,
            'upload_id' => $uploadId,
            'name' => mb_substr($name, 0, 255),
            'size' => $size,
            'part_bytes' => $partBytes,
            'parts_count' => $partsCount,
            'created_at' => time(),
        ];
        $this->saveSession($token, $session);

        return new JsonResponse([
            'token' => $token,
            'part_bytes' => $partBytes,
            'parts_count' => $partsCount,
        ], StatusCode::CREATED);
    }

    /** @param array<string,mixed> $session */
    private function uploadPart(ServerRequestInterface $request, string $token, array $session, int $part): ResponseInterface
    {
        $partsCount = (int) $session['parts_count'];
        $partBytes = (int) $session['part_bytes'];
        $totalSize = (int) $session['size'];

        if ($part < 1 || $part > $partsCount) {
            throw new ValidationException("Numéro de morceau invalide ({$part}/{$partsCount}).", 'part');
        }

        $expected = $part === $partsCount
            ? $totalSize - ($partsCount - 1) * $partBytes
            : $partBytes;

        $bytes = (string) $request->getBody();
        if (strlen($bytes) !== $expected) {
            throw new ValidationException("Taille de morceau inattendue ({$part}/{$partsCount}).", 'part');
        }

        $this->mediaStore->uploadPart((string) $session['key'], (string) $session['upload_id'], $part, $bytes);

        return new JsonResponse(['part' => $part, 'ok' => true]);
    }

    /** @param array<string,mixed> $session */
    private function complete(
        string $token,
        array $session,
        \Workspace\Domain\Entities\WorkspaceEntity $workspace,
        \Conversation\Domain\Entities\ConversationEntity $conversation,
    ): ResponseInterface {
        $key = (string) $session['key'];
        $uploadId = (string) $session['upload_id'];
        $partsCount = (int) $session['parts_count'];
        $size = (int) $session['size'];

        $parts = $this->mediaStore->parts($key, $uploadId);
        if (count($parts) !== $partsCount || array_sum(array_column($parts, 'size')) !== $size) {
            throw new UnprocessableEntityException('Des morceaux du fichier sont manquants.');
        }

        $this->mediaStore->complete(
            $key,
            $uploadId,
            array_map(static fn(array $p): string => $p['etag'], $parts),
        );

        // Sniff actual MIME type from the first 64 KB (never trust filename alone).
        $head = $this->mediaStore->stream($key, 'bytes=0-65535');
        $mime = $head === null
            ? 'application/octet-stream'
            : (strtolower((string) (new finfo(FILEINFO_MIME_TYPE))->buffer($head['body']->getContents())) ?: 'application/octet-stream');

        if (in_array($mime, self::BLOCKED_MIMES, true)) {
            $this->mediaStore->delete($key);
            $this->quotas->release($workspace, Quota::STORAGE_BYTES, $size);
            $this->deleteSession($token);
            throw new ValidationException('Ce type de fichier n’est pas autorisé.', 'file');
        }

        $attachment = $this->attachments->storeFromMediaStore(
            $conversation,
            $key,
            (string) $session['name'],
            $mime,
            $size,
        );
        $this->deleteSession($token);

        return new JsonResponse(ConversationTurns::fileView($attachment), StatusCode::CREATED);
    }

    /** @param array<string,mixed> $session */
    private function abortSession(string $token, array $session, \Workspace\Domain\Entities\WorkspaceEntity $workspace): void
    {
        try {
            $this->mediaStore->abort((string) $session['key'], (string) $session['upload_id']);
        } catch (Throwable) {
            // Already aborted or expired.
        }
        $this->quotas->release($workspace, Quota::STORAGE_BYTES, (int) $session['size']);
        $this->deleteSession($token);
    }

    /** @return array<string,mixed> */
    private function loadSession(string $token, string $workspaceId, string $conversationId): array
    {
        $path = $this->sessionPath($token);
        if (!is_file($path)) {
            throw new NotFoundException(param: 'token');
        }
        $data = json_decode((string) file_get_contents($path), true);
        if (
            !is_array($data)
            || ($data['workspace_id'] ?? '') !== $workspaceId
            || ($data['conversation_id'] ?? '') !== $conversationId
        ) {
            throw new NotFoundException(param: 'token');
        }

        return $data;
    }

    /** @param array<string,mixed> $session */
    private function saveSession(string $token, array $session): void
    {
        $dir = rtrim($this->cacheDir, '/') . '/chat-multipart';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        file_put_contents($this->sessionPath($token), json_encode($session, JSON_THROW_ON_ERROR), LOCK_EX);
    }

    private function deleteSession(string $token): void
    {
        @unlink($this->sessionPath($token));
    }

    private function sessionPath(string $token): string
    {
        return rtrim($this->cacheDir, '/') . '/chat-multipart/' . $token . '.json';
    }
}
