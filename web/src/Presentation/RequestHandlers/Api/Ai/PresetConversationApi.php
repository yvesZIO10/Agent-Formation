<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\CreateConversationFromPresetCommand;
use Ai\Application\Services\GenerationFailureClassifier;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Exceptions\ApiException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\ToolAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Resources\Api\ConversationResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Preset\Domain\Placeholder\ParserService;
use Preset\Domain\ValueObjects\Status;
use Preset\Domain\ValueObjects\Type;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Starts a chat from a Writer preset, as the wizard's submit target.
 *
 * Returns the conversation with its seed message already in place; the browser
 * then navigates to the chat page, which streams the reply through the ordinary
 * message endpoint.
 */
#[Route(path: '/preset/[uuid:pid]', method: RequestMethod::POST)]
class PresetConversationApi extends ConversationApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private ParserService $parser,
        private ToolAccessControl $tools,
    ) {}

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'model' => 'required|string',
            'answers' => 'sometimes|array',
            'source_id' => 'nullable|uuid',
        ]);

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        // Covers both tools: the Writer needs Chat, since what it produces is
        // a conversation.
        $this->tools->denyUnlessWriterGranted($ws);

        $payload = (object) ($request->getParsedBody() ?? []);
        $presetId = $request->getAttribute('pid');

        $preset = $this->readPreset($presetId);

        if (
            $preset->getType() !== Type::COMPLETION
            || $preset->getStatus() !== Status::ACTIVE
        ) {
            throw new HttpException(statusCode: StatusCode::NOT_FOUND);
        }

        $config = $ws->getSubscription()?->getPlan()->getConfig();

        // The plan can whitelist which presets a workspace may use. This check
        // used to live in the completions endpoint, which the wizard replaces.
        if (
            $config
            && $config->presets !== null
            && !in_array($presetId, $config->presets)
        ) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        $answers = $this->normalizeAnswers($payload->answers ?? null);

        $this->assertRequiredAnswers($preset, $answers);

        $cmd = new CreateConversationFromPresetCommand(
            $ws,
            $user,
            $preset,
            (string) $payload->model
        );

        $cmd->answers = $answers;
        $cmd->sourceId = isset($payload->source_id) ? (string) $payload->source_id : null;

        try {
            /** @var ConversationEntity */
            $conversation = $this->dispatcher->dispatch($cmd);
        } catch (ApiException|ClientExceptionInterface $th) {
            // A provider failing during the chosen source's excerpt search —
            // out of credit, unreachable, refusing. Said as the chat says it,
            // rather than as an unexpected error.
            $failure = (new GenerationFailureClassifier())->classify($th);

            // Nothing else calls a provider before the chat opens, so the
            // source is the cause. It is remembered per template, so without
            // naming it every later run would fail the same way.
            throw new HttpException(
                message: $failure->message . ' ' . __('The chosen source could not be read: try again, or remove it to generate without it.'),
                statusCode: StatusCode::SERVICE_UNAVAILABLE,
                previous: $th,
                errorCode: $failure->code,
            );
        }

        return new JsonResponse(
            new ConversationResource($conversation, ['messages'])
        );
    }

    /**
     * Flatten the posted answers into plain rows.
     *
     * RequestBodyParserMiddleware decodes JSON without assoc, so a posted list
     * of objects arrives as an array of stdClass — array access on those rows
     * would fatal.
     *
     * @return array<int, array{name: string, label: string, value: string}>
     */
    private function normalizeAnswers(mixed $answers): array
    {
        if (!is_array($answers)) {
            return [];
        }

        $rows = [];
        foreach ($answers as $answer) {
            $answer = (array) $answer;

            if (!isset($answer['name']) || !is_scalar($answer['name'])) {
                continue;
            }

            $rows[] = [
                'name' => (string) $answer['name'],
                'label' => is_scalar($answer['label'] ?? null)
                    ? (string) $answer['label'] : '',
                'value' => is_scalar($answer['value'] ?? null)
                    ? (string) $answer['value'] : '',
            ];
        }

        return $rows;
    }

    private function readPreset(string $id): PresetEntity
    {
        try {
            /** @var PresetEntity */
            return $this->dispatcher->dispatch(new ReadPresetCommand($id));
        } catch (PresetNotFoundException $th) {
            throw new HttpException(statusCode: StatusCode::NOT_FOUND);
        }
    }

    /**
     * The wizard blocks Next on an empty required field, but that is a
     * convenience, not a guarantee — this endpoint is reachable directly.
     *
     * @param array<int, array{name: string, label: string, value: string}> $answers
     */
    private function assertRequiredAnswers(
        PresetEntity $preset,
        array $answers
    ): void {
        $values = [];
        foreach ($answers as $answer) {
            $values[$answer['name']] = trim($answer['value']);
        }

        foreach ($this->parser->parse($preset->getTemplate()->value) as $ph) {
            // Read through jsonSerialize(): PlaceholderInterface promises only
            // that. A builtin (language, tone) reports no `required` at all and
            // always has a usable default, so there is nothing to enforce.
            $definition = $ph->jsonSerialize();

            if (empty($definition['required'])) {
                continue;
            }

            $name = (string) ($definition['name'] ?? '');

            if (($values[$name] ?? '') === '') {
                throw new HttpException(
                    message: sprintf('Missing answer for "%s".', $name),
                    statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                    param: 'answers'
                );
            }
        }
    }
}
