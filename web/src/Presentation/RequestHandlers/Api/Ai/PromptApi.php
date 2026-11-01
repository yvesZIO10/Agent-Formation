<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\ComposePromptCommand;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Writes or rewrites the prompt in an Imagine or Video composer.
 */
#[Route(path: '/prompts', method: RequestMethod::POST)]
class PromptApi extends AiServicesApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,

        #[Inject('option.features.prompt_composer.enhance_enabled')]
        private bool $enhanceEnabled = false,

        #[Inject('option.features.prompt_composer.surprise_enabled')]
        private bool $surpriseEnabled = false,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $this->validateRequest($request);
        $payload = (object) $request->getParsedBody();

        $mode = $payload->mode;

        // The two are switched on separately -- an operator may want prompts
        // written from nothing but not rewritten, or the other way round -- so
        // each mode answers for itself.
        //
        // 404 rather than 403: with the feature off the endpoint does not
        // exist for this installation, and "forbidden" would imply a plan
        // could unlock it.
        $granted = $mode === ComposePromptCommand::MODE_GENERATE
            ? $this->surpriseEnabled
            : $this->enhanceEnabled;

        if (!$granted) {
            throw new HttpException(statusCode: StatusCode::NOT_FOUND);
        }

        if (
            $mode === ComposePromptCommand::MODE_ENHANCE
            && trim((string) ($payload->prompt ?? '')) === ''
        ) {
            throw new HttpException(
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                message: 'A prompt is required to enhance.'
            );
        }

        $cmd = new ComposePromptCommand(
            $ws,
            $user,
            $mode,
            $payload->tool,
            $payload->prompt ?? null
        );

        /** @var string $prompt */
        $prompt = $this->dispatcher->dispatch($cmd);

        return new JsonResponse(['prompt' => $prompt], StatusCode::OK);
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'mode' => 'required|in:enhance,generate',
            'tool' => 'required|in:image,video',
            'prompt' => 'string',
        ]);
    }
}
