<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\WebImport;

use Ai\Application\Services\WebImportFeatureGate;
use Ai\Application\Services\WebIngestionService;
use Ai\Domain\Entities\WebIngestionJobEntity;
use Ai\Domain\Exceptions\WebIngestionJobNotFoundException;
use Ai\Domain\Repositories\WebIngestionJobRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/jobs/[uuid:job_id]', method: RequestMethod::GET)]
final class ReadWorkFolderWebImportJobRequestHandler extends WorkFolderWebImportApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WebIngestionJobRepositoryInterface $jobs,
        private WebIngestionService $ingestion,
        private WebImportFeatureGate $feature,
    ) {}

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // Reading this job is not a read: syncCrawlJob() ingests the crawled
        // pages, creates sources and spends credits. It takes the permission
        // its side effects require, not the one its HTTP verb suggests.
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        $this->feature->assertEnabled($folder->getWorkspace());

        try {
            $job = $this->jobs->ofId(new Id((string) $request->getAttribute('job_id')));
        } catch (WebIngestionJobNotFoundException $exception) {
            throw new NotFoundException(param: 'job_id', previous: $exception);
        }

        if (!$job->getFolder()->getId()->equals($folder->getId())) {
            throw new NotFoundException(param: 'job_id');
        }

        $job = $this->ingestion->syncCrawlJob($job);
        $this->jobs->flush();

        return new JsonResponse($this->jobPayload($job));
    }

    /**
     * @return array<string,mixed>
     */
    private function jobPayload(WebIngestionJobEntity $job): array
    {
        return [
            'id' => (string) $job->getId(),
            'url' => $job->getUrl(),
            'provider_job_id' => $job->getProviderJobId(),
            'status' => $job->getStatus(),
            'limit' => $job->getLimit(),
            'credits_used' => $job->getCreditsUsed(),
            'metadata' => $job->getMetadata(),
            // Flattened so the interface can render a progress bar without
            // knowing the metadata's shape.
            'ingested' => (int) ($job->getMetadata()['ingested'] ?? 0),
            'total' => (int) ($job->getMetadata()['total'] ?? 0),
            'imported_count' => (int) ($job->getMetadata()['imported_count'] ?? 0),
            'created_at' => $job->getCreatedAt()->getTimestamp(),
            'updated_at' => $job->getUpdatedAt()?->getTimestamp(),
        ];
    }
}
