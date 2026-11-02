<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Infrastructure\Payments\Paystack\PaystackClient;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** The fake server of the browser tests cannot be reached from production. */
final class PaystackBaseUrlTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('PAYSTACK_BASE_URL');
        putenv('ENVIRONMENT=test');
        unset($_ENV['PAYSTACK_BASE_URL'], $_SERVER['PAYSTACK_BASE_URL']);
        $_ENV['ENVIRONMENT'] = 'test';
    }

    /** @dataProvider environments */
    public function testTheTargetDependsOnTheEnvironment(string $environment, string $expected): void
    {
        foreach (['PAYSTACK_BASE_URL' => 'http://fake-paystack:8080', 'ENVIRONMENT' => $environment] as $name => $value) {
            putenv("$name=$value");
            $_ENV[$name] = $value;
        }

        $http = new class implements ClientInterface {
            public string $host = '';

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->host = $request->getUri()->getHost();

                return new JsonResponse(['status' => true]);
            }
        };

        (new PaystackClient($http, new RequestFactory(), new StreamFactory(), 'sk_test_x'))->send('GET', '/transaction/verify/x');

        self::assertSame($expected, $http->host);
    }

    /** @return iterable<string,array{string,string}> */
    public static function environments(): iterable
    {
        yield 'local' => ['local', 'fake-paystack'];
        yield 'production' => ['prod', 'api.paystack.co'];
    }
}
