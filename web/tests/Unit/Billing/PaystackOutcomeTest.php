<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Exceptions\UnknownOutcomeException;
use Billing\Infrastructure\Payments\Helper;
use Billing\Infrastructure\Payments\Paystack\Paystack;
use Billing\Infrastructure\Payments\Paystack\PaystackClient;
use Closure;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response\HtmlResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriFactoryInterface;
use RuntimeException;
use Shared\Infrastructure\Crypto\EncrypterInterface;

/** Only a clear no is a refusal: anything else may have moved the money, and is never sent again blindly. */
final class PaystackOutcomeTest extends TestCase
{
    /**
     * @dataProvider answers
     * @param Closure():ResponseInterface $answer
     * @param class-string<PaymentException> $expected
     */
    public function testATransferIsRefusedOnlyByAClearNo(Closure $answer, string $expected): void
    {
        $http = new class ($answer) implements ClientInterface {
            /** @param Closure():ResponseInterface $answer */
            public function __construct(private Closure $answer)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return ($this->answer)();
            }
        };
        $paystack = new Paystack(
            new PaystackClient($http, new RequestFactory(), new StreamFactory(), 'sk_test_x'),
            $this->createStub(Helper::class),
            $this->createStub(UriFactoryInterface::class),
            $this->createStub(EncrypterInterface::class),
        );

        try {
            $paystack->transfer('RCP_1', 12000, 'pay-x-1', 'Ventes');
            self::fail('A transfer with no yes went through.');
        } catch (PaymentException $error) {
            self::assertSame($expected, $error::class);
        }
    }

    /** @return iterable<string,array{Closure():ResponseInterface,class-string<PaymentException>}> */
    public static function answers(): iterable
    {
        yield 'refused' => [static fn(): ResponseInterface => new JsonResponse(['status' => false, 'message' => 'Your balance is not enough'], 400), PaymentException::class];
        yield 'server error' => [static fn(): ResponseInterface => new JsonResponse(['status' => false, 'message' => 'Server error'], 500), UnknownOutcomeException::class];
        yield 'unreadable' => [static fn(): ResponseInterface => new HtmlResponse('<html>Bad gateway</html>', 502), UnknownOutcomeException::class];
        yield 'no answer' => [static fn(): ResponseInterface => throw new class ('timeout') extends RuntimeException implements ClientExceptionInterface {
        }, UnknownOutcomeException::class];
    }
}
