<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Market;

use Agent\Application\CompanyLogos;
use Agent\Application\MediaPlayback;
use Agent\Infrastructure\MediaStore;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Stream;
use Learning\Application\CourseFiles;
use Learning\Application\CourseVideos;
use Learning\Application\Market;
use Learning\Application\Reviews;
use Learning\Domain\Entities\CourseEntity;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\AbstractRequestHandler;
use Presentation\RequestHandlers\Api\Workspaces\ServesCourseFiles;
use Presentation\RequestHandlers\Api\Workspaces\ServesMedia;
use Presentation\Response\JsonResponse;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * The public shop window of the market place (lot 6, palier 6, PR 2), with no sign-in: the courses on sale, the
 * page of one, the logo of the company that sells it, and what its lessons open to all show, under the same
 * paths as inside a company. A course not on sale, a lesson not open to all, anything of another course, is a 404.
 */
#[Path('/api/market')]
#[Route(path: '', method: RequestMethod::GET)]
#[Route(path: '/cards', method: RequestMethod::GET)]
#[Route(path: '/courses/[uuid:lid]', method: RequestMethod::GET)]
#[Route(path: '/courses/[uuid:lid]/logo', method: RequestMethod::GET)]
#[Route(path: '/courses/[uuid:lid]/reviews', method: RequestMethod::GET)]
#[Route(path: '/courses/[uuid:lid]/media/[uuid:mid]', method: RequestMethod::GET)]
#[Route(path: '/courses/[uuid:lid]/media/[uuid:mid]/hls/[:name]', method: RequestMethod::GET)]
#[Route(path: '/courses/[uuid:lid]/media/[uuid:mid]/[key|subtitles|guide:part]', method: RequestMethod::GET)]
#[Route(path: '/courses/[uuid:lid]/course-files/[uuid:zid]/content', method: RequestMethod::GET)]
#[Route(path: '/courses/[uuid:lid]/course-files/[uuid:zid]/hls/[:name]', method: RequestMethod::GET)]
#[Route(path: '/courses/[uuid:lid]/course-files/[uuid:zid]/key', method: RequestMethod::GET)]
class ShopWindowRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    use ServesMedia;
    use ServesCourseFiles;

    public function __construct(
        private Market $market,
        private MediaPlayback $playback,
        private CompanyLogos $logos,
        private MediaStore $store,
        private CourseFiles $files,
        private CourseVideos $videos,
        private Reviews $reviews,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $lid = $request->getAttribute('lid');
        // The cards of a visitor's basket, kept in their browser (PR 4).
        if (str_ends_with($request->getUri()->getPath(), '/cards')) {
            $ids = $request->getQueryParams()['ids'] ?? '';
            try {
                $cards = $this->market->cards(is_string($ids) ? explode(',', $ids) : [], $request->getQueryParams()['coupon'] ?? null);
            } catch (\InvalidArgumentException $invalid) {
                throw new \Presentation\Exceptions\HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_coupon');
            }

            return new JsonResponse(['data' => $cards], headers: ['Cache-Control' => 'no-store']);
        }
        if ($lid === null) {
            $query = $request->getQueryParams();

            return new JsonResponse(['data' => $this->market->home(
                is_string($query['q'] ?? null) ? $query['q'] : '',
                is_string($query['category'] ?? null) ? $query['category'] : null,
            )], headers: ['Cache-Control' => 'no-store']);
        }
        $path = $request->getUri()->getPath();
        $base = "/api/market/courses/{$lid}";
        $mid = $request->getAttribute('mid');
        $zid = $request->getAttribute('zid');

        return $this->market->sold((string) $lid, function (CourseEntity $course, array $row) use ($request, $path, $base, $mid, $zid): ResponseInterface {
            if ($mid !== null) {
                $asset = $this->market->video($course, $row, (string) $mid) ?? throw new NotFoundException(param: 'mid');
                $media = "{$base}/media/{$mid}";
                if ($request->getAttribute('name') === null && $request->getAttribute('part') === null) {
                    $view = $this->playback->view($asset, $media);
                    // The logo of the guide read here; the staged documents stay inside the company.
                    $view['guide']['logo_url'] = $view['guide']['logo_url'] === null ? null : "{$base}/logo";
                    unset($view['presentation']);

                    return new JsonResponse(['data' => $view], headers: ['Cache-Control' => 'no-store']);
                }

                return $this->serveMedia($asset, $request, $media);
            }
            if ($zid !== null) {
                $file = $this->market->file($course, $row, (string) $zid, isset($request->getQueryParams()['download'])) ?? throw new NotFoundException(param: 'zid');
                if (str_ends_with($path, '/content')) {
                    return $this->content($file, $request);
                }

                return $this->stream($file, $request);
            }
            if (str_ends_with($path, '/reviews')) {
                // The reviews of the buyers only, read by anyone: those of the employees stay inside.
                return new JsonResponse(['data' => $this->reviews->of($course, null, buyersOnly: true)], headers: ['Cache-Control' => 'no-store']);
            }
            if (str_ends_with($path, '/logo')) {
                $png = $this->logos->png($course->getWorkspace()) ?? throw new NotFoundException(param: 'logo');
                $stream = new Stream('php://temp', 'wb+');
                $stream->write($png);
                $stream->rewind();

                return new Response($stream, StatusCode::OK, [
                    'Content-Type' => 'image/png',
                    'Cache-Control' => 'public, max-age=3600',
                    'X-Content-Type-Options' => 'nosniff',
                    'Content-Security-Policy' => "default-src 'none'; sandbox",
                ]);
            }

            $viewer = $request->getAttribute(UserEntity::class);

            return new JsonResponse(['data' => $this->market->page($course, $row, $viewer instanceof UserEntity ? $viewer : null)], headers: ['Cache-Control' => 'no-store']);
        }) ?? throw new NotFoundException(param: 'lid');
    }
}
