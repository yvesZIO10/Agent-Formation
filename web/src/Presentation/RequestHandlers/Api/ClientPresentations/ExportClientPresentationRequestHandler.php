<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\ClientPresentations;

use ClientPresentation\Application\Services\ClientPresentationPublicAccess;
use ClientPresentation\Application\Services\ClientPresentationRenderer;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\DownloadResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Pdf\SimplePdfGenerator;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/export/[*:format]', method: RequestMethod::GET)]
class ExportClientPresentationRequestHandler extends ClientPresentationsApi implements RequestHandlerInterface
{
    public function __construct(
        private ClientPresentationRenderer $renderer,
        private ClientPresentationPublicAccess $publicAccess,
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationCommentRepositoryInterface $comments,
        private ClientPresentationRecipientRepositoryInterface $recipients
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $presentation = $this->findPresentation(
            $this->presentations,
            (string) $request->getAttribute('id'),
            $request->getAttribute(WorkspaceEntity::class),
            $request->getAttribute(UserEntity::class),
            \Access\Domain\ValueObjects\AccessCapability::DOWNLOAD,
        );
        $format = strtolower((string) $request->getAttribute('format'));
        if (!in_array($format, ['html', 'pdf'], true)) {
            throw new ValidationException(__('Invalid export format.'), 'format');
        }

        $metadata = $presentation->getMetadata();
        $share = is_array($metadata['share'] ?? null) ? $metadata['share'] : [];
        $analytics = is_array($metadata['analytics'] ?? null) ? $metadata['analytics'] : [];
        $exports = is_array($analytics['exports'] ?? null) ? $analytics['exports'] : [];
        $exports[$format] = ((int) ($exports[$format] ?? 0)) + 1;
        $analytics['exports'] = $exports;
        $this->mergeMetadata($presentation, ['analytics' => $analytics]);
        $this->presentations->flush();

        if ($format === 'html') {
            $html = $this->renderer->exportHtml(
                $presentation->getTitle(),
                $this->publicAccess->publicContent($presentation),
                $share
            );
            return new DownloadResponse($html, $this->filename($presentation->getTitle(), 'html'), strlen($html));
        }

        $markdown = $this->renderer->exportMarkdown($presentation->getTitle(), $presentation->getContent());
        $pdf = (new SimplePdfGenerator())->generate($presentation->getTitle(), $markdown);

        return new DownloadResponse($pdf, $this->filename($presentation->getTitle(), 'pdf'), strlen($pdf));
    }
}
