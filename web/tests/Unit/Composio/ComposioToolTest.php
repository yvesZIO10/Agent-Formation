<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Tools\CallException;
use Composio\Application\ComposioUsageRecorder;
use Composio\Domain\Repositories\ComposioExecutionRepositoryInterface;
use Composio\Infrastructure\Http\ComposioCatalog;
use Composio\Infrastructure\Http\ComposioClient;
use Composio\Infrastructure\Tools\ComposioTool;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The envelope below is what backend.composio.dev really returned for
 * GMAIL_GET_PROFILE on a connected account: {data, successful, error,
 * log_id}. Two things follow from having seen it.
 */
final class ComposioToolTest extends TestCase
{
    public function testAnEmptySchemaIsSentAsAnObjectNotAList(): void
    {
        $sent = null;
        $definitions = $this->tool(['successful' => true], $sent)->getDefinitions();

        self::assertSame('{"type":"object","properties":{}}', json_encode($definitions));
    }

    public function testTheModelReceivesTheDataAndNotTheEnvelope(): void
    {
        $sent = null;
        $tool = $this->tool([
            'successful' => true,
            'error' => null,
            'log_id' => 'log_1',
            'data' => ['emailAddress' => 'someone@example.com', 'messagesTotal' => 3],
        ], $sent);

        $response = $tool->call(
            $this->conversation(),
            $this->createMock(WorkspaceEntity::class),
            $this->user(),
        );

        $this->assertSame(
            '{"emailAddress":"someone@example.com","messagesTotal":3}',
            $response->content,
        );
    }

    /** Audit AX Brain 02/10: a passage read in this answer could ask for the e-mail to be sent. */
    public function testNoWriteInAnAnswerThatReadInternalDocuments(): void
    {
        $conversation = $this->conversation();
        \Ai\Application\Services\Tools\InternalKnowledgeTurn::mark($conversation);
        try {
            $sent = null;
            $write = $this->tool(['successful' => true, 'data' => []], $sent, readOnly: false);
            $response = $write->call($conversation, $this->createMock(WorkspaceEntity::class), $this->user());
            self::assertNull($sent, 'Nothing reached Composio.');
            self::assertStringStartsWith('Not done', $response->content);

            $read = $this->tool(['successful' => true, 'data' => ['ok' => true]], $sent);
            self::assertSame('{"ok":true}', $read->call($conversation, $this->createMock(WorkspaceEntity::class), $this->user())->content);
        } finally {
            \Ai\Application\Services\Tools\InternalKnowledgeTurn::forget();
        }
    }

    /**
     * Fifty full e-mails came back as megabytes and stopped a routine run at
     * the database write (24/09): a large result is cut, and says how to ask for less.
     */
    public function testALargeResultIsCutAndTellsTheModelToAskForLess(): void
    {
        $sent = null;
        $tool = $this->tool(['successful' => true, 'data' => ['messages' => array_fill(0, 50, ['body' => str_repeat('é', 5000)])]], $sent);

        $response = $tool->call($this->conversation(), $this->createMock(WorkspaceEntity::class), $this->user());
        $decoded = json_decode($response->content, true);

        $this->assertLessThan(ComposioTool::MAX_RESULT_BYTES + 2000, strlen($response->content));
        $this->assertTrue($decoded['truncated']);
        $this->assertStringContainsString('max_results', $decoded['note']);
        $this->assertTrue(mb_check_encoding($decoded['partial'], 'UTF-8'));
    }

    /**
     * Composio answers 200 for an action that failed. Passing that envelope
     * on would have the assistant read an error object as a finding and
     * report it as fact.
     */
    public function testAnActionThatFailedIsRaisedRatherThanReported(): void
    {
        $sent = null;
        $tool = $this->tool([
            'successful' => false,
            'error' => 'Insufficient permission',
            'data' => [],
        ], $sent);

        $this->expectException(CallException::class);
        $this->expectExceptionMessageMatches('/did not succeed.*Insufficient permission/');

        $tool->call(
            $this->conversation(),
            $this->createMock(WorkspaceEntity::class),
            $this->user(),
        );
    }

    /** Composio wants the person named alongside the account. */
    public function testTheCallNamesTheAccountAndThePerson(): void
    {
        $sent = null;
        $tool = $this->tool(['successful' => true, 'data' => []], $sent);

        $tool->call(
            $this->conversation(),
            $this->createMock(WorkspaceEntity::class),
            $this->user(),
        );

        $this->assertInstanceOf(RequestInterface::class, $sent);
        $body = (string) $sent->getBody();
        $this->assertStringContainsString('"connected_account_id":"ca_test"', $body);
        $this->assertStringContainsString('"user_id":"018f2c11-0000-7000-8000-000000000000"', $body);
        // Une action sans argument doit voyager en objet, pas en tableau.
        $this->assertStringContainsString('"arguments":{}', $body);
    }

    /** @param array<string,mixed> $envelope */
    private function tool(array $envelope, ?RequestInterface &$sent, bool $readOnly = true): ComposioTool
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use (&$sent, $envelope): ResponseInterface {
                $sent = $request;
                $response = new Response('php://memory', 200);
                $response->getBody()->write((string) json_encode($envelope));
                $response->getBody()->rewind();

                return $response;
            }
        );

        $client = new ComposioClient(
            $transport,
            new RequestFactory(),
            new StreamFactory(),
            'secret-key',
        );

        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([]);

        $executions = $this->createMock(ComposioExecutionRepositoryInterface::class);

        return new ComposioTool(
            new ComposioCatalog($client),
            new CostCalculator($registry, []),
            new ComposioUsageRecorder(
                $executions,
                $this->createMock(EntityManagerInterface::class),
            ),
            'composio__gmail_get_profile',
            'GMAIL_GET_PROFILE',
            'gmail',
            'Reads the profile.',
            ['type' => 'object', 'properties' => []],
            'ca_test',
            $readOnly,
        );
    }

    private function user(): UserEntity
    {
        $user = $this->createMock(UserEntity::class);
        $user->method('getId')->willReturn(new Id('018f2c11-0000-7000-8000-000000000000'));

        return $user;
    }

    private function conversation(): ConversationEntity
    {
        $conversation = $this->createMock(ConversationEntity::class);
        $conversation->method('getId')->willReturn(new Id('018f2c11-0000-7000-8000-00000000c0c0'));
        $conversation->method('getWorkspace')->willReturn(
            $this->createMock(WorkspaceEntity::class)
        );

        return $conversation;
    }
}
