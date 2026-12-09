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
        $format = strtolower((string) ($text('format') ?? ''));
        try {
            if (($workspace !== null && !Uuid::isValid($workspace)) || ($before !== null && !ctype_digit($before))) {
                throw new InvalidArgumentException('filter');
            }
            $page = $this->journal->page([
                'workspace' => $workspace === null ? null : strtolower($workspace),
                'family' => $text('family'),
                'event_type' => $text('event_type'),
                'outcome' => $text('outcome'),
                'actor' => $text('actor'),
                'from' => $text('from'),
                'to' => $text('to'),
                'before' => $before === null ? null : (int) $before,
                'limit' => in_array($format, ['csv', 'json'], true) ? 1000 : null,
            ]);
        } catch (InvalidArgumentException $bad) {
            throw new HttpException(message: 'This filter is not valid.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_filter', previous: $bad);
        }

        if ($format === 'json') {
            return new JsonResponse(
                $page['data'],
                headers: [
                    'Cache-Control' => 'no-store, private',
                    'Content-Disposition' => 'attachment; filename="audit-journal.json"',
                ],
            );
        }

        if ($format === 'csv') {
            $safe = static function (string $val): string {
                if ($val !== '' && in_array($val[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                    $val = "'" . $val;
                }
                return '"' . str_replace('"', '""', $val) . '"';
            };
            $lines = ['id,occurred_at,event_type,outcome,actor_type,actor_name,subject_type,subject_name,company,metadata'];
            foreach ($page['data'] as $row) {
                $company = $row['company'] ?? '';
                $companyName = is_array($company) ? (string) ($company['name'] ?? '') : (string) $company;
                $lines[] = implode(',', [
                    $safe((string) ($row['id'] ?? '')),
                    $safe((string) ($row['at'] ?? '')),
                    $safe((string) ($row['type'] ?? '')),
                    $safe((string) ($row['outcome'] ?? '')),
                    $safe((string) ($row['actor']['type'] ?? '')),
                    $safe((string) ($row['actor']['name'] ?? '')),
                    $safe((string) ($row['subject']['type'] ?? '')),
                    $safe((string) ($row['subject']['name'] ?? '')),
                    $safe($companyName),
                    $safe(json_encode($row['metadata'] ?? [], JSON_UNESCAPED_UNICODE) ?: '{}'),
                ]);
            }
            $resp = (new \Presentation\Response\Response())
                ->withHeader('Content-Type', 'text/csv; charset=utf-8')
                ->withHeader('Content-Disposition', 'attachment; filename="audit-journal.csv"')
                ->withHeader('Cache-Control', 'no-store, private');
            $resp->getBody()->write("\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n");

            return $resp;
        }

        return new JsonResponse($page + ['families' => $this->journal->families()], headers: ['Cache-Control' => 'no-store']);
    }
}
