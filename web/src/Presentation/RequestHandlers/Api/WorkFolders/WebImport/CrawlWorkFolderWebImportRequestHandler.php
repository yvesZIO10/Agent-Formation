<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\WebImport;

use Ai\Application\Services\WebImportFeatureGate;
use Ai\Application\Services\WebIngestionCrawlAdmissionService;
use Ai\Application\Services\WebIngestionService;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/crawl', method: RequestMethod::POST)]
final class CrawlWorkFolderWebImportRequestHandler extends WorkFolderWebImportApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private WebIngestionService $ingestion,
        private WebIngestionCrawlAdmissionService $admission,
        private WebImportFeatureGate $feature,
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'url' => 'required|url',
            'limit' => 'integer',
        ]);

        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        $this->feature->assertEnabled($folder->getWorkspace());
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (array) $request->getParsedBody();
        $idempotencyKey = $this->idempotencyKey($request);
        $payload['idempotency_key'] = $idempotencyKey;
        $selectedUrls = $this->stringList($payload['selected_urls'] ?? []);

        try {
            if ($selectedUrls !== []) {
                $results = $this->ingestion->importUrls($folder, $user, $selectedUrls, [
                    'origin' => 'web_import',
                    'idempotency_key' => $idempotencyKey,
                ]);

                return (new JsonResponse([
                    'mode' => 'selected_urls',
                    'idempotency_key' => $idempotencyKey,
                    'results' => $results,
                    // Whatever the run could not reach, so the caller can offer
                    // to resume instead of leaving the reader to guess.
                    'remaining' => count(array_filter(
                        $results,
                        static fn(array $item): bool => ($item['status'] ?? '') === 'skipped',
                    )),
                ]))->withHeader('Idempotency-Key', $idempotencyKey);
            }

            $limit = max(1, (int) ($payload['limit'] ?? 25));
            if (
                $limit > 25
                && ($payload['confirmed_over_default_limit'] ?? false) !== true
            ) {
                throw new ValidationException(
                    'Confirmation is required before crawling more than 25 pages.',
                    'confirmed_over_default_limit'
                );
            }

            // Persist the pending job and its credit reservation before the
            // provider receives the crawl request. A crash after launch can
            // then be recovered from this durable record.
            $job = $this->admission->admitAndLaunch(
                $folder,
                $user,
                (string) $payload['url'],
                $limit,
                $payload,
            );

            $status = $job->isLaunching()
                ? StatusCode::ACCEPTED
                : StatusCode::CREATED;

            return (new JsonResponse(
                $this->jobPayload($job),
                $status,
            ))->withHeader('Idempotency-Key', $idempotencyKey);
        } catch (WebResearchRequestException $exception) {
            throw new HttpException(
                'The Web import could not be completed.',
                StatusCode::UNPROCESSABLE_ENTITY,
                previous: $exception,
                errorCode: 'web_provider_error',
            );
        }
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $items = [];
        foreach ($value as $item) {
            $item = trim((string) $item);
            if ($item !== '') {
                $items[$item] = $item;
            }
        }

        return array_values($items);
    }

    /**
     * @return array<string,mixed>
     */
    private function jobPayload(\Ai\Domain\Entities\WebIngestionJobEntity $job): array
    {
        return [
            'id' => (string) $job->getId(),
            'url' => $job->getUrl(),
            'provider_job_id' => $job->getProviderJobId(),
            'status' => $job->getStatus(),
            'limit' => $job->getLimit(),
            'credits_used' => $job->getCreditsUsed(),
            'metadata' => $job->getMetadata(),
            'idempotency_key' => $job->getMetadata()['idempotency_key']
                ?? null,
            'ingested' => 0,
            'total' => 0,
            'imported_count' => 0,
        ];
    }
}
