<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Ai\Application\InlineAssistService;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Http\Message\CallbackStream;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * « Ask the AI » on a passage of the canvas: routes through unified `InlineAssistService`
 * (`LlmGateway::ROLE_FAST`, Anthropic direct + OpenRouter) and streams `delta` SSE frames.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/assist', method: RequestMethod::POST)]
class ConversationAssistRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public const MAX_TEXT = InlineAssistService::MAX_TEXT;
    public const MAX_INSTRUCTION = InlineAssistService::MAX_INSTRUCTION;
    public const ACTIONS = InlineAssistService::ACTIONS;

    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private InlineAssistService $assist,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $this->conversation($this->em, $request, $workspace);
        $this->ensureSubscribed($workspace);

        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $body = is_array($body) ? $body : [];
        $action = (string) ($body['action'] ?? '');
        $text = is_string($body['text'] ?? null) ? trim($body['text']) : '';
        $instruction = is_string($body['instruction'] ?? null) ? trim($body['instruction']) : '';
        if (
            !isset(self::ACTIONS[$action])
            || $text === '' || mb_strlen($text) > self::MAX_TEXT
            || mb_strlen($instruction) > self::MAX_INSTRUCTION
            || ($action === 'custom' && $instruction === '')
        ) {
            throw new HttpException(message: 'Nothing to rewrite.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_assist');
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        return (new Response())
            ->withHeader('Content-Type', 'text/event-stream; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Accel-Buffering', 'no')
            ->withBody(new CallbackStream(fn() => $this->stream($workspace, $body)));
    }

    /** @param array<string,mixed> $body */
    private function stream(WorkspaceEntity $workspace, array $body): string
    {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        $send = static function (string $event, array $data): void {
            echo "event: {$event}\ndata: " . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
            flush();
        };
        try {
            $this->assist->streamRewrite(
                $workspace,
                $body,
                static function (string $delta) use ($send): void {
                    $send('delta', ['text' => $delta]);
                },
            );
            $send('done', []);
        } catch (RuntimeException $e) {
            $send('error', ['message' => $e->getMessage()]);
        } catch (Throwable) {
            $send('error', ['message' => "La réponse de l'IA s'est arrêtée avant la fin."]);
        }

        return '';
    }
}
