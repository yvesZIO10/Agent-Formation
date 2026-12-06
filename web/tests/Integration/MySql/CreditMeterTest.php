<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Infrastructure\ClaudeRelay;
use Ai\Application\AiModels;
use Ai\Infrastructure\OpenRouterCatalog;
use Billing\Application\Services\CreditMeter;
use Billing\Application\Services\CreditRates;
use Billing\Application\Services\Credits;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use Doctrine\DBAL\ParameterType;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Presentation\Middlewares\ExceptionMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Tests\Support\FakeGuardedClient;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Crédit unifié, PR 3: every answer of Claude is paid by the workspace of the request, from its `usage`, at the
 * lines of « Coûts et crédits » (1000 credits a dollar, 20 % of margin here); refused before the call when nothing
 * is left; free outside a workspace.
 */
final class CreditMeterTest extends HttpTestCase
{
    private Company $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company('meter');
        $this->planCredits(1000);
        $this->scope()->reset();
        $this->scope()->enter($this->workspace(), $this->em()->find(UserEntity::class, $this->c->creator->getId()));
    }

    public function testAnAnswerIsPaidFromItsUsageAndStaysReadable(): void
    {
        $claude = new FakeGuardedClient([new Response\JsonResponse([
            'content' => [['type' => 'text', 'text' => 'Bonjour']],
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 200, 'cache_read_input_tokens' => 10_000, 'cache_creation_input_tokens' => 0],
        ])]);

        $answer = $this->relay($claude)->send('{"model":"claude-sonnet-5-5","messages":[]}');

        self::assertSame('Bonjour', json_decode($answer->getBody()->getContents(), true)['content'][0]['text'], 'the caller still reads the whole answer');
        // Sonnet at 20 %: 2.5 credits a thousand tokens in, 12.5 out, 0.25 read from the cache.
        self::assertSame([['kind' => 'text', 'reference' => 'claude-sonnet-5-5', 'amount' => -7.5, 'creator' => 1]], $this->entries());
    }

    public function testAStreamedAnswerIsPaidWhenItIsRead(): void
    {
        $sse = "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"usage\":{\"input_tokens\":2000,\"output_tokens\":1}}}\n\n"
            . "event: content_block_delta\ndata: {\"type\":\"content_block_delta\",\"delta\":{\"type\":\"text_delta\",\"text\":\"Bonjour\"}}\n\n"
            . "event: message_delta\ndata: {\"type\":\"message_delta\",\"usage\":{\"output_tokens\":400}}";
        $stream = $this->relay(new FakeGuardedClient([new Response\TextResponse($sse)]))->stream('{"model":"claude-haiku-5-5","stream":true}');
        self::assertSame([], $this->entries(), 'nothing before the answer is read');

        self::assertSame($sse, $stream->body());
        // Haiku at 20 %: 0.125 credit a thousand tokens in, 0.625 out; the last line has no end of line.
        self::assertSame([['kind' => 'text', 'reference' => 'claude-haiku-5-5', 'amount' => -0.5, 'creator' => 1]], $this->entries());
    }

    public function testNothingLeftRefusesBeforeTheCall(): void
    {
        $this->planCredits(0);
        $claude = new FakeGuardedClient([new Response\JsonResponse(['usage' => ['input_tokens' => 1]])]);
        try {
            $this->relay($claude)->send('{"model":"claude-sonnet-5-5"}');
            self::fail('refused');
        } catch (InsufficientCreditsException) {
            self::assertSame([], $claude->requests, 'Claude is never called');
        }

        $refused = $this->service(ExceptionMiddleware::class)->process(new ServerRequest(), new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new InsufficientCreditsException(0.0, 0.0);
            }
        });
        self::assertSame(402, $refused->getStatusCode());
        self::assertSame('credits_exhausted', json_decode((string) $refused->getBody(), true)['code'], 'the screens offer to top up on this code');
    }

    public function testAMessageIsRefusedBeforeItIsKept(): void
    {
        $this->planCredits(0);
        $this->scope()->disable();
        $conversation = $this->json($this->request('POST', "/api/workspaces/{$this->c->id()}/conversations", $this->c->creator, []));

        $refused = $this->request('POST', "/api/workspaces/{$this->c->id()}/conversations/{$conversation['id']}/messages", $this->c->creator, ['text' => 'Bonjour']);
        self::assertSame(402, $refused->getStatusCode(), (string) $refused->getBody());
        self::assertSame('credits_exhausted', $this->json($refused)['code']);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM conversation_message'), 'nothing kept');
    }

    public function testOutsideAWorkspaceNobodyPays(): void
    {
        $this->planCredits(0);
        $this->scope()->disable();
        $claude = new FakeGuardedClient([new Response\JsonResponse(['usage' => ['input_tokens' => 1000]])]);

        self::assertSame(200, $this->relay($claude)->send('{"model":"claude-sonnet-5-5"}')->getStatusCode(), 'the super-admin, the platform\'s own work');
        self::assertSame([], $this->entries());
    }

    private function relay(FakeGuardedClient $claude): ClaudeRelay
    {
        $rates = new CreditRates($this->em(), $this->service(AiModels::class), $this->service(OpenRouterCatalog::class), 1000, 20, 600);
        $meter = new CreditMeter($this->service(Credits::class), $rates, $this->scope(), $this->em());

        return new ClaudeRelay($claude, new RequestFactory(), new StreamFactory(), 'sk-ant-only-for-this-test', meter: $meter);
    }

    private function planCredits(int $credits): void
    {
        $this->connection()->executeStatement(
            'UPDATE plan_snapshot SET creator_credits = ? WHERE id = ?',
            [$credits, $this->c->subscription->getPlan()->getId()->getValue()->getBytes()],
            [ParameterType::INTEGER, ParameterType::BINARY],
        );
        $this->em()->clear();
    }

    private function workspace(): WorkspaceEntity
    {
        return $this->scope()->global(fn() => $this->em()->find(WorkspaceEntity::class, $this->c->workspace->getId()));
    }

    /** @return list<array{kind:string,reference:?string,amount:float,creator:int}> */
    private function entries(): array
    {
        return array_map(static fn(array $r): array => [
            'kind' => $r['kind'],
            'reference' => $r['reference'],
            'amount' => round((float) $r['amount'], 6),
            'creator' => (int) $r['creator'],
        ], $this->connection()->fetchAllAssociative(
            'SELECT kind, reference, amount, user_id = ? AS creator FROM credit_entry WHERE workspace_id = ? ORDER BY created_at',
            [$this->c->creator->getId()->getValue()->getBytes(), $this->c->workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        ));
    }
}
