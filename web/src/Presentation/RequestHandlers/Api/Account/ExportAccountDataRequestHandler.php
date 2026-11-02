<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Account;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Stream;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\Privacy\PrivacyDataExporter;

#[Route(path: '/export', method: RequestMethod::GET)]
final class ExportAccountDataRequestHandler extends AccountApi implements
    RequestHandlerInterface
{
    public function __construct(
        private PrivacyDataExporter $exporter,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $stream = new Stream('php://temp/maxmemory:1048576', 'w+b');
        $manifest = $this->exporter->writeJson($user, $stream);
        $recordCount = 0;
        foreach ($manifest['categories'] as $category) {
            $recordCount += $category['records'];
        }
        $this->audit?->recordBestEffort(
            'privacy.export',
            'completed',
            'user',
            (string) $user->getId()->getValue(),
            'account',
            (string) $user->getId()->getValue(),
            metadata: [
                'category_count' => count($manifest['categories']),
                'record_count' => $recordCount,
            ],
        );
        $stream->rewind();

        return new Response($stream, headers: [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' =>
                'attachment; filename="agent-formation-data-export.json"',
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
