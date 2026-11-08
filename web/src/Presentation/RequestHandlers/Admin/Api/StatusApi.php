<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Cron\Application\Services\SchedulerHealthProbe;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Cache\CacheItemPoolInterface;

#[Route(path: '/status', method: RequestMethod::GET)]
class StatusApi extends AdminApi implements
    RequestHandlerInterface
{
    public function __construct(
        #[Inject('config.enable_debugging')]
        private bool $isDebug,
        #[Inject('config.enable_caching')]
        private bool $isCache,
        private CacheItemPoolInterface $cachePool,
        #[Inject('config.dirs.webroot')]
        private string $webroot,
        private SchedulerHealthProbe $scheduler,
        #[Inject('version')]
        private string $version,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $manifest = $this->webroot . '/.vite/manifest.json';
        $fileUploads = ini_get('file_uploads');
        $diskFreeSpace = function_exists('disk_free_space') ? @disk_free_space('/') : false;
        $diskTotalSpace = function_exists('disk_total_space') ? @disk_total_space('/') : false;
        $data = [
            'debug' => $this->isDebug,
            'cache' => $this->isCache,
            'environment' => env('ENVIRONMENT'),
            'opcache' => function_exists('opcache_get_status')
                && is_array(opcache_get_status(false)),
            'route_cache' => $this->cacheItemExists('routes'),
            'subscriber_cache' => $this->cacheItemExists('subscribers'),
            'asset_manifest' => file_exists($manifest),
            'asset_version' => is_file($manifest)
                ? substr((string) hash_file('sha256', $manifest), 0, 12)
                : null,
            'database' => true,
            'memory_limit' => ini_get('memory_limit'),
            'file_uploads' => $fileUploads === false
                ? false
                : in_array(strtolower($fileUploads), ['on', 'true', '1', 'yes']),
            'post_max_size' => ini_get('post_max_size'),
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'disk_free_space' => $diskFreeSpace === false
                ? null
                : $this->getHumanReadableSize((int) $diskFreeSpace),
            'disk_total_space' => $diskTotalSpace === false
                ? null
                : $this->getHumanReadableSize((int) $diskTotalSpace),
        ];

        $data['version'] = $this->version;
        $data['cron'] = $this->scheduler->status();

        return new JsonResponse($data);
    }

    private function cacheItemExists(string $key): bool
    {
        try {
            return $this->cachePool->getItem($key)->isHit();
        } catch (\Throwable) {
            return false;
        }
    }

    private function getHumanReadableSize(int $size): string
    {
        $units = array('B', 'kB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB');
        $step = 1024;
        $i = 0;
        while (($size / $step) > 0.9) {
            $size = $size / $step;
            $i++;
        }
        return round($size, 2) . $units[$i];
    }
}
