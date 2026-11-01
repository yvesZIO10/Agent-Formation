<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Infrastructure\Security\CertificateKeyringLoader;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\DownloadResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(
    path: '/settings/microsoft/certificates/[sso|delegated|service:purpose]',
    method: RequestMethod::GET,
)]
final class MicrosoftCertificateDownloadRequestHandler extends AbstractAdminRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(private CertificateKeyringLoader $keyrings)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $purpose = (string) $request->getAttribute('purpose');
        $prefix = match ($purpose) {
            'sso' => 'MICROSOFT_SSO',
            'delegated' => 'MICROSOFT_GRAPH_DELEGATED',
            'service' => 'MICROSOFT_GRAPH_SERVICE',
            default => throw new NotFoundException(),
        };
        $version = trim((string) env($prefix . '_CERTIFICATE_CURRENT_VERSION', ''));
        $entry = $version !== '' ? ($this->keyrings->load($prefix)[$version] ?? null) : null;
        $certificate = is_array($entry)
            ? base64_decode((string) ($entry['certificate_b64'] ?? ''), true)
            : false;
        if (!is_string($certificate) || $certificate === '') {
            throw new NotFoundException();
        }

        return new DownloadResponse(
            $certificate,
            'avatawork-' . $purpose . '-certificate.pem',
            headers: ['Content-Type' => 'application/x-pem-file'],
        );
    }
}
