<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Agent\Application\GuidePages;
use Agent\Application\RenderLinks;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Infrastructure\MediaStore;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Stream;
use Learning\Application\Certificates;
use Presentation\Exceptions\NotFoundException;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;

/**
 * A page of a guide for Chromium in the media worker (retours d'essai du
 * 10/11): only by its signed link, for one page of one ready video, for an
 * hour. Anything else is a 404, as for a page that does not exist.
 */
#[Middleware(ExceptionMiddleware::class)]
#[Route(path: '/render/[uuid:id]/[:page]', method: RequestMethod::GET)]
class RenderRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private GuidePages $pages,
        private MediaStore $store,
        private WorkspaceScope $scope,
        private Certificates $certificates,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = (string) $request->getAttribute('id');
        $page = (string) $request->getAttribute('page');
        $query = $request->getQueryParams();
        if (!RenderLinks::valid($id, $page, $query['e'] ?? null, $query['s'] ?? null)) {
            throw new NotFoundException();
        }
        // The signature names one video, or one certificate: it is read whatever the company, as the worker does.
        if ($page === Certificates::PAGE) {
            $html = $this->scope->global(fn(): ?string => $this->certificates->render($id)) ?? throw new NotFoundException();

            return self::html($html, 'https://none.invalid');
        }

        return $this->scope->global(function () use ($id, $page): ResponseInterface {
            $asset = $this->em->find(MediaAssetEntity::class, new Id($id));
            if (!$asset instanceof MediaAssetEntity || $asset->getStatus() !== MediaAssetEntity::READY) {
                throw new NotFoundException();
            }

            return self::html($this->pages->render($asset, $page, inside: true), $this->store->getUrl($asset->prefix() . 'hls/x', 60, inside: true));
        });
    }

    /**
     * A page that loads nothing but the images of the storage it names, and runs nothing.
     */
    public static function html(string $body, string $storage, string $frames = "'none'"): ResponseInterface
    {
        $parts = parse_url($storage);
        $origin = !empty($parts['host'])
            ? ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            : '';
        $imgSrc = $origin !== '' ? "data: {$origin}" : 'data:';
        $stream = new Stream('php://temp', 'wb+');
        $stream->write($body);
        $stream->rewind();

        return new Response($stream, StatusCode::OK, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src {$imgSrc}; style-src 'unsafe-inline'; font-src data:; frame-ancestors {$frames}",
        ]);
    }
}
