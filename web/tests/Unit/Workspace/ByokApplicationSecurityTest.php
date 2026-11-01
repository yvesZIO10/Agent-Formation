<?php

declare(strict_types=1);

namespace Tests\Unit\Workspace;

use Ai\Infrastructure\Services\Anthropic\Client as AnthropicClient;
use Ai\Infrastructure\Services\OpenAi\Client as OpenAiClient;
use Ai\Infrastructure\Services\ProviderNetwork\AuthenticatedProviderRequestPolicy;
use Application;
use Easy\Container\Container;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Presentation\Middlewares\ByokMiddleware;
use Presentation\Resources\Api\WorkspaceResource;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Tests\Support\InMemoryKeyEncryptionKeyProvider;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\Entities\UserEntity;
use Workspace\Application\CommandHandlers\UpdateWorkspaceCommandHandler;
use Workspace\Application\Commands\UpdateWorkspaceCommand;
use Workspace\Domain\Events\WorkspaceUpdatedEvent;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use Workspace\Domain\ValueObjects\ByokProvider;
use Workspace\Infrastructure\Security\ByokSecretCipher;
use Workspace\Infrastructure\Security\ByokKeyContext;
use Workspace\Infrastructure\Security\EnvironmentKeyEncryptionKeyProvider;
use Workspace\Infrastructure\WorkspaceModuleBootstrapper;

final class ByokApplicationSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('sodium')) {
            self::markTestSkipped('ext-sodium is required for KEY-401 tests.');
        }
    }

    public function testUpdateHandlerNeverWritesNewPlaintext(): void
    {
        $workspace = $this->workspace();
        $repository = $this->createMock(WorkspaceRepositoryInterface::class);
        $repository->method('ofId')->willReturn($workspace);
        $users = $this->createMock(UserRepositoryInterface::class);
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(WorkspaceUpdatedEvent::class))
            ->willReturnArgument(0);
        $cipher = new ByokSecretCipher(
            InMemoryKeyEncryptionKeyProvider::oneVersion(),
        );
        $handler = new UpdateWorkspaceCommandHandler(
            $repository,
            $users,
            $events,
            $cipher,
        );
        $command = new UpdateWorkspaceCommand((string) $workspace->getId());
        $command->replaceOpenaiApiKey('replacement-test-value');

        $updated = $handler->handle($command);

        self::assertNull(
            $updated->getOpenaiApiKey()->legacyValueForMigration()
        );
        self::assertTrue($updated->getOpenaiApiKey()->isEncrypted());
        self::assertSame(
            'replacement-test-value',
            $cipher->decrypt(
                (string) $workspace->getId(),
                ByokProvider::OpenAI,
                $updated->getOpenaiApiKey(),
            ),
        );
    }

    public function testMiddlewareDecryptsJustInTimeAndClearsRequestState(): void
    {
        $workspace = $this->workspace();
        $cipher = new ByokSecretCipher(
            InMemoryKeyEncryptionKeyProvider::oneVersion(),
        );
        $workspace->setOpenaiApiKey($cipher->encrypt(
            (string) $workspace->getId(),
            ByokProvider::OpenAI,
            'runtime-test-value',
        ));
        $context = new ByokKeyContext();
        $middleware = new ByokMiddleware(
            $cipher,
            $context,
            true,
            false,
        );
        $handler = new class ($context) implements RequestHandlerInterface {
            public ?string $observed = null;

            public function __construct(private ByokKeyContext $context)
            {
            }

            public function handle(
                ServerRequestInterface $request,
            ): ResponseInterface {
                $value = $this->context->get(ByokProvider::OpenAI);
                $this->observed = is_string($value) ? $value : null;

                return new Response();
            }
        };
        $request = (new ServerRequest())->withAttribute(
            \Workspace\Domain\Entities\WorkspaceEntity::class,
            $workspace,
        );

        $middleware->process($request, $handler);

        self::assertSame('runtime-test-value', $handler->observed);
        self::assertNull($context->get(ByokProvider::OpenAI));
        self::assertNull($context->get(ByokProvider::Anthropic));
    }

    public function testWorkspaceResourceExposesOnlyConfiguredState(): void
    {
        $workspace = $this->workspace();
        $secret = 'resource-test-value';
        $cipher = new ByokSecretCipher(
            InMemoryKeyEncryptionKeyProvider::oneVersion(),
        );
        $workspace->setAnthropicApiKey($cipher->encrypt(
            (string) $workspace->getId(),
            ByokProvider::Anthropic,
            $secret,
        ));

        $payload = (new WorkspaceResource($workspace, ['private']))
            ->jsonSerialize();
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);

        self::assertSame([
            'openai' => ['configured' => false],
            'anthropic' => ['configured' => true],
        ], $payload['byok']);
        self::assertStringNotContainsString($secret, $encoded);
        self::assertStringNotContainsString('ciphertext', $encoded);
        self::assertStringNotContainsString('fingerprint', $encoded);
    }

    public function testProviderClientsReadEphemeralContextAtCallTime(): void
    {
        $http = new class implements ClientInterface {
            /** @var list<RequestInterface> */
            public array $requests = [];

            public function sendRequest(
                RequestInterface $request,
            ): ResponseInterface {
                $this->requests[] = $request;

                return new Response();
            }
        };
        $context = new ByokKeyContext();
        $openai = new OpenAiClient(
            $http,
            new RequestFactory(),
            new StreamFactory(),
            new AuthenticatedProviderRequestPolicy(),
            'platform-openai-test-value',
            $context,
        );
        $anthropic = new AnthropicClient(
            $http,
            new RequestFactory(),
            new StreamFactory(),
            'platform-anthropic-test-value',
            $context,
        );

        $context->set(ByokProvider::OpenAI, 'workspace-openai-test-value');
        $context->set(ByokProvider::Anthropic, 'workspace-anthropic-test-value');
        $openai->sendRequest('GET', 'v1/models');
        $anthropic->sendRequest('GET', 'v1/models');
        $context->clear();
        $openai->sendRequest('GET', 'v1/models');
        $anthropic->sendRequest('GET', 'v1/models');

        self::assertSame(
            'Bearer workspace-openai-test-value',
            $http->requests[0]->getHeaderLine('Authorization'),
        );
        self::assertSame(
            'workspace-anthropic-test-value',
            $http->requests[1]->getHeaderLine('X-Api-Key'),
        );
        self::assertSame(
            'Bearer platform-openai-test-value',
            $http->requests[2]->getHeaderLine('Authorization'),
        );
        self::assertSame(
            'platform-anthropic-test-value',
            $http->requests[3]->getHeaderLine('X-Api-Key'),
        );
    }

    public function testFrontendAndApiRequireExplicitReplaceOrDelete(): void
    {
        $root = dirname(__DIR__, 3);
        $handler = file_get_contents(
            $root . '/src/Presentation/RequestHandlers/Api/Workspaces/'
            . 'UpdateWorkspaceRequestHandler.php'
        );
        $javascript = file_get_contents(
            $root . '/resources/assets/js/app/workspace.js'
        );
        $template = file_get_contents(
            $root . '/resources/views/templates/app/workspace/overview.twig'
        );

        self::assertIsString($handler);
        self::assertIsString($javascript);
        self::assertIsString($template);
        self::assertStringContainsString('api_key_action', $handler);
        self::assertStringContainsString("'replace'", $javascript);
        self::assertStringContainsString("'delete'", $javascript);
        self::assertStringNotContainsString(
            '$store.workspace.openai_api_key',
            $javascript . $template,
        );
        self::assertStringNotContainsString(
            '$store.workspace.anthropic_api_key',
            $javascript . $template,
        );
    }

    public function testProductionBootstrapRejectsMissingKeyring(): void
    {
        $container = new Container();
        $application = new Application($container, true);
        $bootstrapper = new WorkspaceModuleBootstrapper(
            $application,
            $container,
            'prod',
            EnvironmentKeyEncryptionKeyProvider::class,
        );

        $this->expectException(\RuntimeException::class);
        $bootstrapper->bootstrap();
    }

    public function testSchemaIsAdditiveAndRemovesPlaintextUniqueness(): void
    {
        $root = dirname(__DIR__, 3);
        $mysql = file_get_contents(
            $root . '/migrations/mysql/Version44000.php'
        );
        $sqlite = file_get_contents(
            $root . '/migrations/sqlite/Version44000.php'
        );
        $mapping = file_get_contents(
            $root . '/src/Workspace/Domain/ValueObjects/ApiKey.php'
        );

        foreach ([$mysql, $sqlite] as $migration) {
            self::assertIsString($migration);
            foreach (
                [
                    'api_key_ciphertext',
                    'api_key_nonce',
                    'api_key_wrapped_dek',
                    'api_key_wrapped_dek_nonce',
                    'api_key_version',
                    'api_key_fingerprint',
                ] as $column
            ) {
                self::assertStringContainsString($column, $migration);
            }
            self::assertStringContainsString('DROP INDEX', $migration);
        }

        self::assertIsString($mapping);
        self::assertStringContainsString('unique: false', $mapping);
        self::assertStringNotContainsString('public readonly ?string $value', $mapping);
    }

    private function workspace(): \Workspace\Domain\Entities\WorkspaceEntity
    {
        return (new UserEntity(
            new Email('byok-owner@example.test'),
            new FirstName('BYOK'),
            new LastName('Owner'),
        ))->getCurrentWorkspace();
    }
}
