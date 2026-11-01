<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Domain\Services\AiServiceFactoryInterface;
use Billing\Domain\Services\BillingService;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\EventStream\Streamer;
use Presentation\Validation\Validator;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;

#[Route(path: '/[uuid:id]/inline-ai', method: RequestMethod::POST)]
class GenerateEditorInlineAiRequestHandler extends EditorApi implements RequestHandlerInterface
{
    use InlineAiGeneration;

    /** The page's text the AI reads for reference: cut past this, never refused (same cap as an import). */
    private const DOCUMENT_CONTEXT_MAX = 200_000;

    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private Validator $validator,
        private AiServiceFactoryInterface $factory,
        private Streamer $streamer,
        private EntityManagerInterface $em,
        private EventDispatcherInterface $events,
        private WorkspaceModelAccessService $modelAccess,
        private ?BillingService $billing = null,

        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // The text to rewrite is refused past the import cap rather than cut:
        // its answer replaces it in the page.
        $this->validator->validateRequest($request, [
            'action' => 'required|string|max:80',
            'selection' => 'sometimes|nullable|string|max:200000',
            'block_markdown' => 'sometimes|nullable|string|max:200000',
            'document_context' => 'sometimes|nullable|string',
            'instruction' => 'sometimes|nullable|string|max:4000',
            'model' => 'sometimes|nullable|string',
        ]);

        $document = $this->document(
            $request,
            $this->dispatcher,
            $this->accessControl,
            Permission::LIBRARY_ITEM_EDIT
        );
        $payload = (object) $request->getParsedBody();
        $model = $this->resolveModel(
            (string) ($payload->model ?? $document->getModel()->value ?? ''),
            $document->getWorkspace()
        );

        $generator = $this->generate($model, [
            'action' => (string) $payload->action,
            'selection' => (string) ($payload->selection ?? ''),
            'block' => (string) ($payload->block_markdown ?? ''),
            // ponytail: cut from the start; a target past the cap loses its surroundings. Keep the passage around it if that matters.
            'document' => mb_substr(
                (string) ($payload->document_context ?? $document->getContent()->value ?? ''),
                0,
                self::DOCUMENT_CONTEXT_MAX,
            ),
            'instruction' => (string) ($payload->instruction ?? ''),
            'title' => (string) ($document->getTitle()->value ?? ''),
            // The page's instructions, then its folder's (e13).
            'guidance' => (new \Ai\Application\Services\DocumentInstructions($this->em ?? null))->prompt($document),
        ], $document->getWorkspace());

        return $this->eventStream($generator);
    }
}
