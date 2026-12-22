<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Agent\Application\FilmJobs;
use Agent\Application\MediaJobs;
use Agent\Infrastructure\FilmStudioHeartbeat;
use Agent\Application\WorkstationSupervision;
use Agent\Infrastructure\MediaStore;
use Agent\Infrastructure\MediaWorkerHeartbeat;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Cron\Application\Services\SchedulerHealthProbe;
use Learning\Application\ComposioConnector;
use Presentation\RequestHandlers\Health\HealthRequestHandler;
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
        private MediaStore $store,
        private MediaWorkerHeartbeat $worker,
        private WorkstationSupervision $supervision,
        private ComposioConnector $composio,
        #[Inject('config.dirs.private')]
        private string $privateDir,
        #[Inject('option.anthropic.api_key')]
        private ?string $anthropicKey = null,
        #[Inject('option.openai.api_key')]
        private ?string $openaiKey = null,
        #[Inject('option.openrouter.api_key')]
        private ?string $openrouterKey = null,
        #[Inject('option.paystack.secret_key')]
        private ?string $paystackKey = null,
        #[Inject('option.mail.transport')]
        private ?string $mailTransport = null,
        private ?FilmStudioHeartbeat $studio = null,
        private ?FilmJobs $films = null,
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
        $data['videos'] = $this->videos($request);
        $data['films'] = $this->studio === null || $this->films === null
            ? null
            : self::films($this->studio, $this->films->waiting(), trim((string) $this->anthropicKey) !== '');
        $data['workstations'] = $this->supervision->fleetHealthCounts();
        $data['integrations'] = [
            'claude' => trim((string) $this->anthropicKey) !== '',
            'openai' => trim((string) $this->openaiKey) !== '',
            'openrouter' => trim((string) $this->openrouterKey) !== '',
            'composio' => $this->composio->isConfigured(),
            'paystack' => trim((string) $this->paystackKey) !== '' || trim((string) ($_ENV['PAYSTACK_SECRET_KEY'] ?? getenv('PAYSTACK_SECRET_KEY') ?: '')) !== '',
            'mail_transport' => trim((string) ($this->mailTransport ?: env('MAIL_TRANSPORT', 'null'))),
        ];
        $data['services'] = [
            'demo_browser' => $this->probeService(rtrim((string) env('DEMO_BROWSER_URL', 'http://demo-browser:3100'), '/') . '/health'),
            'webinar_relay' => $this->probeService(rtrim((string) env('WEBINAR_RELAY_URL', 'http://webinar-relay:3200'), '/') . '/health'),
        ];
        // The backup of the night (scripts/backup.sh), on the server only.
        $backup = HealthRequestHandler::lastBackup($this->privateDir);
        $data['backup'] = [
            'at' => $backup === null ? null : date(DATE_ATOM, $backup),
            'fresh' => $backup !== null && time() - $backup <= HealthRequestHandler::BACKUP_MAX_AGE,
        ];

        return new JsonResponse($data);
    }

    /**
     * The storage of the videos, its CORS rule for this domain, and the media worker. Silent for up to 30 minutes
     * while it prepares a video: past that, the platform gives its job up (MediaJobs::STALE_MINUTES).
     *
     * @return array{storage:bool,bucket:string,host:string,browser:?bool,worker:string,worker_seen_at:?string}
     */
    private function videos(ServerRequestInterface $request): array
    {
        $storage = $this->store->isConfigured() && $this->store->reachable();
        $uri = $request->getUri();
        $forwardedProto = strtolower(trim(explode(',', $request->getHeaderLine('X-Forwarded-Proto'))[0] ?? ''));
        $siteDomain = trim((string) env('SITE_DOMAIN', ''));
        $scheme = $forwardedProto === 'https'
            || $uri->getScheme() === 'https'
            || ($siteDomain !== '' && strcasecmp($uri->getHost(), $siteDomain) === 0 && strtolower((string) env('ENVIRONMENT', 'prod')) === 'prod')
            ? 'https'
            : ($uri->getScheme() ?: 'http');
        $seen = $this->worker->last();
        $age = $seen === null ? null : time() - $seen;

        return [
            'storage' => $storage,
            'bucket' => $this->store->bucket(),
            'host' => $this->store->host(),
            'browser' => $storage ? $this->store->readableFrom($scheme . '://' . $uri->getAuthority()) : null,
            'worker' => match (true) {
                $age === null => 'missing',
                $age <= 60 => 'healthy',
                $age <= MediaJobs::STALE_MINUTES * 60 => 'busy',
                default => 'stale',
            },
            'worker_seen_at' => $seen === null ? null : date(DATE_ATOM, $seen),
        ];
    }

    /**
     * The film studio: it calls every 15 to 20 seconds, even while it makes a film, so two minutes of silence mean it
     * is stopped. Its key is the one of the administration (Settings → Claude), or one it holds itself (.env.film).
     *
     * @return array{studio:string,seen_at:?string,key:bool,waiting:int}
     */
    public static function films(FilmStudioHeartbeat $studio, int $waiting, bool $adminKey): array
    {
        $seen = $studio->last();
        $alive = $seen !== null && time() - $seen <= 120;

        return [
            'studio' => $seen === null ? 'missing' : ($alive ? 'healthy' : 'stale'),
            'seen_at' => $seen === null ? null : date(DATE_ATOM, $seen),
            'key' => $adminKey || ($alive && $studio->ownKey()),
            'waiting' => $waiting,
        ];
    }

    private function cacheItemExists(string $key): bool
    {
        try {
            return $this->cachePool->getItem($key)->isHit();
        } catch (\Throwable) {
            return false;
        }
    }

    private function probeService(string $url): bool
    {
        if (!str_starts_with($url, 'http://') && !str_starts_with($url, 'https://')) {
            return false;
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 1.5,
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            return false;
        }
        $statusLine = $http_response_header[0] ?? '';

        return str_contains($statusLine, ' 200 ');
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
