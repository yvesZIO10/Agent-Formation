<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\StatusCode;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\Performance\PerformanceRecorder;
use RuntimeException;
use Throwable;

final class ResponsePersistenceFinalizer
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
        private ?PerformanceRecorder $performance = null,
    ) {
    }

    public function finalize(
        ResponseInterface $response,
        ?ServerRequestInterface $request = null,
    ): ResponseInterface {
        if ($response->getStatusCode() >= 400) {
            $this->discardPendingChanges('error-response');
            return $response;
        }

        try {
            if ($this->entityManager->getConnection()->isTransactionActive()) {
                throw new RuntimeException(
                    'A request returned with an active database transaction.',
                );
            }
            if ($this->canSkipUnchangedRead($request)) {
                return $response;
            }

            if ($this->performance === null) {
                $this->entityManager->flush();
            } else {
                $this->performance->measure(
                    'doctrine.flush',
                    fn() => $this->entityManager->flush(),
                    ['method' => $request?->getMethod()],
                );
            }
            return $response;
        } catch (Throwable $exception) {
            $this->logger->error('Request persistence failed before emission', [
                'exception' => $exception,
                'status' => $response->getStatusCode(),
            ]);
            $this->discardPendingChanges('persistence-failure');

            return (new EmptyResponse(StatusCode::INTERNAL_SERVER_ERROR))
                ->withHeader('Cache-Control', 'no-store')
                ->withHeader('X-Content-Type-Options', 'nosniff');
        }
    }

    private function canSkipUnchangedRead(?ServerRequestInterface $request): bool
    {
        if ($request === null || !in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true)) {
            return false;
        }

        $unitOfWork = $this->entityManager->getUnitOfWork();
        $unitOfWork->computeChangeSets();

        return $unitOfWork->getScheduledEntityInsertions() === []
            && $unitOfWork->getScheduledEntityUpdates() === []
            && $unitOfWork->getScheduledEntityDeletions() === []
            && $unitOfWork->getScheduledCollectionUpdates() === []
            && $unitOfWork->getScheduledCollectionDeletions() === [];
    }

    private function discardPendingChanges(string $reason): void
    {
        try {
            $connection = $this->entityManager->getConnection();
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->entityManager->clear();
        } catch (Throwable $exception) {
            $this->logger->error('Request persistence discard failed', [
                'exception' => $exception,
                'reason' => $reason,
            ]);
        }
    }
}
