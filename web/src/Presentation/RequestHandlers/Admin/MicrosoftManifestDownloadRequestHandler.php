<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\DownloadResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(
    path: '/settings/microsoft/manifests/[sso|delegated|service:purpose]',
    method: RequestMethod::GET,
)]
final class MicrosoftManifestDownloadRequestHandler extends AbstractAdminRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        #[Inject('config.dirs.root')]
        private string $rootDir,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $purpose = (string) $request->getAttribute('purpose');
        // The production kit outside development: the non-production one names
        // the apps "NonProduction".
        $stage = in_array(strtolower(trim((string) env('ENVIRONMENT', 'production'))), ['dev', 'development', 'local'], true)
            ? 'nonproduction' : 'production';
        $basename = match ($purpose) {
            'sso' => 'avatawork-sso.' . $stage . '.template.json',
            'delegated' => 'avatawork-sharepoint-delegated.' . $stage . '.template.json',
            'service' => 'avatawork-sharepoint-service.' . $stage . '.template.json',
            default => throw new NotFoundException(),
        };
        $path = $this->rootDir . '/docs/microsoft-integration/entra/' . $basename;
        $manifest = is_file($path) ? file_get_contents($path) : false;
        if (!is_string($manifest) || $manifest === '') {
            throw new NotFoundException();
        }

        $host = $request->getUri()->getHost();
        if ($host === '') {
            throw new NotFoundException();
        }
        $manifest = str_replace(
            ['staging.avatawork.example', '__NONPRODUCTION_HOST__', 'app.avatawork.example', '__PRODUCTION_HOST__'],
            [$host, $host, $host, $host],
            $manifest,
        );

        return new DownloadResponse(
            $manifest,
            'avatawork-' . $purpose . '-manifest.json',
        );
    }
}
