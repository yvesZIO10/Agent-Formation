<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\Azure\Client;
use InvalidArgumentException;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

final class AzureClientSecurityTest extends TestCase
{
    /** @dataProvider invalidRegionProvider */
    public function testItRejectsRegionHostInjection(string $region): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::never())->method('sendRequest');

        $this->expectException(InvalidArgumentException::class);
        $this->azure($client, $region)->sendRequest('POST', '/synthesize');
    }

    public function testItBindsCredentialToMicrosoftSpeechOrigin(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())
            ->method('sendRequest')
            ->with(self::callback(function (RequestInterface $request): bool {
                return (string) $request->getUri()
                        === 'https://westeurope.tts.speech.microsoft.com/synthesize'
                    && $request->getHeaderLine('Ocp-Apim-Subscription-Key')
                        === 'azure-test-secret';
            }))
            ->willReturn(new Response());

        $this->azure($http, 'westeurope')->sendRequest(
            'POST',
            '/synthesize',
        );
    }

    public function testItRejectsProtectedHeaderOverride(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::never())->method('sendRequest');

        $this->expectException(InvalidArgumentException::class);
        $this->azure($http, 'westeurope')->sendRequest(
            'POST',
            '/synthesize',
            headers: ['OCP-APIM-SUBSCRIPTION-KEY' => 'attacker-value'],
        );
    }

    /** @return iterable<string,array{string}> */
    public static function invalidRegionProvider(): iterable
    {
        yield 'host and fragment' => ['attacker.example/#'];
        yield 'userinfo' => ['user@attacker'];
        yield 'path' => ['westeurope/attacker'];
        yield 'control' => ["westeurope\r\nHost: attacker"];
    }

    private function azure(ClientInterface $http, string $region): Client
    {
        return new Client(
            $http,
            new RequestFactory(),
            new StreamFactory(),
            $region,
            'azure-test-secret',
        );
    }
}
