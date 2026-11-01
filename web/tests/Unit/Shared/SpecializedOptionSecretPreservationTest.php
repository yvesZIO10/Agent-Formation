<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Option\Application\OptionSecretPolicy;
use Option\Application\OptionSubmissionSecretPreserver;
use Option\Infrastructure\OptionResolver;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Admin\Api\Options\SaveOpenAiOptionsRequestHandler;
use Presentation\Validation\Validator;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

final class SpecializedOptionSecretPreservationTest extends TestCase
{
    public function testOpenAiRouteRestoresSecretsBeforeValidationAndSave(): void
    {
        $resolver = $this->createMock(OptionResolver::class);
        $resolver->method('getOptionMap')->willReturn([
            'option' => [
                'openai' => [
                    'api_secret_key' => 'sk-current',
                    'webhook_secret' => 'whsec-current',
                ],
            ],
        ]);
        $preserver = new OptionSubmissionSecretPreserver(
            $resolver,
            new OptionSecretPolicy()
        );

        $validatedAuthorization = null;
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient
            ->expects(self::once())
            ->method('sendRequest')
            ->willReturnCallback(
                function (RequestInterface $request) use (
                    &$validatedAuthorization
                ): Response {
                    $validatedAuthorization = $request->getHeaderLine('Authorization');
                    return new Response();
                }
            );

        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validate');

        $commands = [];
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->method('dispatch')
            ->willReturnCallback(function (object $command) use (&$commands): null {
                $commands[] = $command;
                return null;
            });

        $handler = new SaveOpenAiOptionsRequestHandler(
            $httpClient,
            new RequestFactory(),
            $validator,
            $dispatcher,
            $preserver
        );
        $response = $handler->handle(
            (new ServerRequest())->withParsedBody([
                'openai' => [
                    'api_secret_key' => OptionSecretPolicy::SENTINEL,
                    'webhook_secret' => OptionSecretPolicy::SENTINEL,
                ],
            ])
        );

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('Bearer sk-current', $validatedAuthorization);
        self::assertCount(1, $commands);

        $saved = json_decode($commands[0]->value->value ?? '', true);
        self::assertSame('sk-current', $saved['api_secret_key'] ?? null);
        self::assertSame('whsec-current', $saved['webhook_secret'] ?? null);
        self::assertStringNotContainsString(
            OptionSecretPolicy::SENTINEL,
            $commands[0]->value->value ?? ''
        );
    }
}
