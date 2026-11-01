<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\ClientPresentations;

use ClientPresentation\Application\Services\ClientPresentationTemplateCatalog;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/template', method: RequestMethod::POST)]
class ApplyClientPresentationTemplateRequestHandler extends ClientPresentationsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private ClientPresentationTemplateCatalog $templates,
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationCommentRepositoryInterface $comments,
        private ClientPresentationRecipientRepositoryInterface $recipients
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'template' => 'required|string|max:80',
        ]);

        $presentation = $this->findPresentation(
            $this->presentations,
            (string) $request->getAttribute('id'),
            $request->getAttribute(WorkspaceEntity::class),
            $request->getAttribute(UserEntity::class),
            \Access\Domain\ValueObjects\AccessCapability::EDIT,
        );
        $payload = (object) ($request->getParsedBody() ?: []);
        $content = $this->templates->content((string) $payload->template);
        if (!$content) {
            throw new ValidationException(__('Presentation template not found.'), 'template');
        }

        $presentation->setContent($this->appendTemplateContent($presentation, $content));
        $this->mergeMetadata($presentation, ['template' => (string) $payload->template]);
        $this->presentations->flush();

        return new JsonResponse($this->resource($presentation, $this->comments, $this->recipients));
    }

    private function appendTemplateContent(ClientPresentationEntity $presentation, array $templateContent): array
    {
        $current = $this->normalizeContent($presentation->getContent());
        $template = $this->normalizeContent($templateContent);
        $blocks = $current['blocks'];
        $added = $template['blocks'];

        // Blank lines at the end are room to type: the template takes their place.
        while ($blocks !== [] && $this->isBlankLine($blocks[array_key_last($blocks)])) {
            array_pop($blocks);
        }

        // One title, the presentation's: the template's heading gives way to
        // the one already there, or takes the presentation's name.
        if ($added !== [] && $this->isTitle($added[0])) {
            if (array_filter($blocks, fn (array $block): bool => $this->isTitle($block)) !== []) {
                array_shift($added);
            } else {
                $added[0]['data']['text'] = htmlspecialchars($presentation->getTitle(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }

        return [
            'time' => (int) floor(microtime(true) * 1000),
            'blocks' => array_merge($blocks, $added),
            'version' => $current['version'] ?: $template['version'],
        ];
    }

    private function isTitle(array $block): bool
    {
        return ($block['type'] ?? null) === 'header' && (int) ($block['data']['level'] ?? 0) === 1;
    }

    private function isBlankLine(array $block): bool
    {
        return ($block['type'] ?? null) === 'paragraph'
            && trim(strip_tags((string) ($block['data']['text'] ?? ''))) === ''
            && trim((string) ($block['data']['hint'] ?? '')) === '';
    }
}
