<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use Composio\Application\ComposioRequestException;
use Composio\Infrastructure\Http\ComposioCatalog;
use Composio\Infrastructure\Http\ComposioClient;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\SimpleCache\CacheInterface;

final class ComposioCatalogTest extends TestCase
{
    public function testLaterPagesSupplyMailboxActionsAndDeduplicateOverlaps(): void
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport->expects(self::exactly(2))->method('sendRequest')->willReturnCallback(
            static function (RequestInterface $request): Response {
                parse_str($request->getUri()->getQuery(), $query);
                self::assertSame('outlook', $query['toolkit_slug']);
                $payload = isset($query['cursor'])
                    ? ['items' => [['slug' => 'OUTLOOK_CREATE_DRAFT'], ['slug' => 'OUTLOOK_LIST_MESSAGES']], 'next_cursor' => null]
                    : ['items' => [['slug' => 'OUTLOOK_CREATE_DRAFT']], 'next_cursor' => 'next+/='];
                if (isset($query['cursor'])) {
                    self::assertSame('next+/=', $query['cursor']);
                }
                $response = new Response();
                $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));
                $response->getBody()->rewind();
                return $response;
            },
        );
        $actions = (new ComposioCatalog(new ComposioClient($transport, new RequestFactory(), new StreamFactory(), 'test')))->actions('outlook');
        self::assertSame(['OUTLOOK_CREATE_DRAFT', 'OUTLOOK_LIST_MESSAGES'], array_column($actions, 'slug'));
    }

    public function testRepeatedCursorFailsWithoutCachingIncompleteCatalogue(): void
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport->expects(self::exactly(2))->method('sendRequest')->willReturnCallback(static function (): Response {
            $response = new Response();
            $response->getBody()->write('{"items":[],"next_cursor":"repeated"}');
            $response->getBody()->rewind();
            return $response;
        });
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::never())->method('set');
        $this->expectException(ComposioRequestException::class);
        (new ComposioCatalog(new ComposioClient($transport, new RequestFactory(), new StreamFactory(), 'test'), $cache))->actions('outlook');
    }
}
