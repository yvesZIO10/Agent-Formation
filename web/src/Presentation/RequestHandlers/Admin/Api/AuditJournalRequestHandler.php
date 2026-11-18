<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Audit\AuditJournal;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Throwable;

/**
 * The signed ledger on screen, for the super-admin (lot 6, palier 7, PR 6): a page of entries, filtered by company,
 * kind and day, the latest first; and the check of the whole chain, which tells if any entry was changed.
 */
#[Route(path: '/audit', method: RequestMethod::GET)]
#[Route(path: '/audit/verify', method: RequestMethod::GET)]
class AuditJournalRequestHandler extends AdminApi implements RequestHandlerInterface
{
    public function __construct(private AuditJournal $journal, private SecurityAuditTrail $audit)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (str_ends_with($request->getUri()->getPath(), '/verify')) {
            try {
                return new JsonResponse(['data' => ['ok' => true, 'entries' => $this->audit->verify()]]);
            } catch (Throwable $failed) {
                // The reason is one of a few fixed sentences: no entry is quoted.
                return new JsonResponse(['data' => ['ok' => false, 'reason' => $failed->getMessage()]]);
            }
        }

        $query = $request->getQueryParams();
        $text = static fn(string $key): ?string => is_string($query[$key] ?? null) && $query[$key] !== '' ? $query[$key] : null;
        $workspace = $text('workspace');
        $before = $text('before');
        try {
            if (($workspace !== null && !Uuid::isValid($workspace)) || ($before !== null && !ctype_digit($before))) {
                throw new InvalidArgumentException('filter');
            }
            $page = $this->journal->page([
                'workspace' => $workspace === null ? null : strtolower($workspace),
                'family' => $text('family'),
                'from' => $text('from'),
                'to' => $text('to'),
                'before' => $before === null ? null : (int) $before,
            ]);
        } catch (InvalidArgumentException $bad) {
            throw new HttpException(message: 'This filter is not valid.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_filter', previous: $bad);
        }

        return new JsonResponse($page + ['families' => $this->journal->families()], headers: ['Cache-Control' => 'no-store']);
    }
}
