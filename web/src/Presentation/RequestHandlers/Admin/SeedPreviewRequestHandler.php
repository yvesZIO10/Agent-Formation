<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Laminas\Diactoros\Stream;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\Response;
use Preset\Infrastructure\Services\SeedCatalog;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The artwork a shipped template comes with, straight off disk.
 *
 * data/seeds is not under the web root, and an entry that has not been
 * imported has no CDN copy yet, so the entry picker reads it through here.
 *
 * Outside /admin/api on purpose: the picker loads these as plain <img> tags,
 * which carry the session cookie but no bearer token, and the API only
 * accepts the token.
 */
#[Route(path: '/seeds/[:key]/[uuid:id]/preview', method: RequestMethod::GET)]
class SeedPreviewRequestHandler extends AbstractAdminRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private SeedCatalog $catalog,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = strtolower((string) $request->getAttribute('id'));

        try {
            $set = $this->catalog->set((string) $request->getAttribute('key'));
        } catch (InvalidArgumentException $th) {
            throw new NotFoundException('Seed set not found', previous: $th);
        }

        // Only artwork that belongs to the set asked about -- the id is also
        // what builds the path, so this keeps the lookup to known files.
        $ids = array_column($this->catalog->rows($set), 'id');
        $path = in_array($id, $ids, true)
            ? $this->catalog->previewPath($id)
            : null;

        if (!$path) {
            throw new NotFoundException('Preview not found');
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return new Response(
            new Stream($path, 'r'),
            headers: [
                'Content-Type' => SeedCatalog::PREVIEW_MIME[$ext] ?? 'application/octet-stream',
                'Content-Length' => (string) filesize($path),
                'Cache-Control' => 'private, max-age=86400',
            ]
        );
    }
}
