<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\AuditDossier;
use Learning\Application\ValueDashboard;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;

/**
 * Lot 14, PR 14.2: Value Dashboard (Brief C1) and Compliance Audit Dossier PDF/CSV exports.
 */
#[Route(path: '/[uuid:id]/value-report', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/audit-dossier.csv', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/audit-dossier.pdf', method: RequestMethod::GET)]
class ValueAndAuditRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private ValueDashboard $valueDashboard,
        private AuditDossier $auditDossier,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $path = $request->getUri()->getPath();
        $query = $request->getQueryParams();

        if (str_ends_with($path, '/value-report')) {
            // Strictly creators, admins, and owners — never learners.
            $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
            $period = is_string($query['period'] ?? null) ? $query['period'] : '90d';

            return new JsonResponse(
                ['data' => $this->valueDashboard->report($workspace, $period)],
                headers: ['Cache-Control' => 'no-store, private'],
            );
        }

        // Audit dossier exports: strictly Admin / Owner + Pro/Enterprise plan guard.
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));
        $courseId = is_string($query['course_id'] ?? null) ? trim($query['course_id']) : null;
        if ($courseId === '') {
            $courseId = null;
        }

        try {
            if (str_ends_with($path, '/audit-dossier.csv')) {
                $csv = $this->auditDossier->exportCsv($workspace, $courseId);
                $response = new Response(
                    status: StatusCode::OK,
                    headers: [
                        'Content-Type' => 'text/csv; charset=utf-8',
                        'Content-Disposition' => 'attachment; filename="dossier-audit.csv"',
                        'Cache-Control' => 'no-store, private',
                        'X-Content-Type-Options' => 'nosniff',
                    ],
                );
                $response->getBody()->write($csv);

                return $response;
            }

            $pdf = $this->auditDossier->exportPdf($workspace, $courseId);
            $response = new Response(
                status: StatusCode::OK,
                headers: [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'attachment; filename="dossier-audit.pdf"',
                    'Cache-Control' => 'no-store, private',
                    'X-Content-Type-Options' => 'nosniff',
                ],
            );
            $response->getBody()->write($pdf);

            return $response;
        } catch (FeatureNotIncludedException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::FORBIDDEN,
                errorCode: 'feature_not_included',
                previous: $e,
            );
        } catch (InvalidArgumentException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::NOT_FOUND,
                errorCode: 'audit_scope_not_found',
                previous: $e,
            );
        }
    }
}
