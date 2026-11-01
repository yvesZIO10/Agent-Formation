<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\ClientPresentations;

use Access\Domain\ValueObjects\AccessCapability;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Billing\Domain\Services\BillingService;
use ClientPresentation\Application\Services\ClientPresentationRenderer;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\EventStream\Streamer;
use Presentation\RequestHandlers\Api\Editor\InlineAiGeneration;
use Presentation\Validation\Validator;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** "/ Ask AI" in a client presentation: new text where the person is writing. */
#[Route(path: '/[uuid:id]/inline-ai', method: RequestMethod::POST)]
class GenerateClientPresentationInlineAiRequestHandler extends ClientPresentationsApi implements RequestHandlerInterface
{
    use InlineAiGeneration;

    public function __construct(
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationRenderer $renderer,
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
        $this->validator->validateRequest($request, [
            'instruction' => 'required|string|max:4000',
            'block_markdown' => 'sometimes|nullable|string',
            'model' => 'sometimes|nullable|string',
        ]);

        $presentation = $this->findPresentation(
            $this->presentations,
            (string) $request->getAttribute('id'),
            $request->getAttribute(WorkspaceEntity::class),
            $request->getAttribute(UserEntity::class),
            AccessCapability::EDIT,
        );
        $payload = (object) $request->getParsedBody();
        $workspace = $presentation->getWorkspace();

        return $this->eventStream($this->generate(
            $this->resolveModel((string) ($payload->model ?? ''), $workspace),
            [
                'action' => 'write',
                'instruction' => (string) $payload->instruction,
                'selection' => '',
                'block' => (string) ($payload->block_markdown ?? ''),
                'document' => $this->renderer->exportMarkdown($presentation->getTitle(), $presentation->getContent()),
                'title' => $presentation->getTitle(),
            ],
            $workspace
        ));
    }
}
