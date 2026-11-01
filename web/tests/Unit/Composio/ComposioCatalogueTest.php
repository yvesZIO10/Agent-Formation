<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use Composio\Infrastructure\Http\ComposioClient;
use Composio\Infrastructure\Http\ComposioToolkitDirectory;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** The catalogue as the administration browses it, on the shapes read from the live service. */
final class ComposioCatalogueTest extends TestCase
{
    /** @var list<string> */
    private array $queries = [];

    /** @var list<string> */
    private array $requests = [];

    /** @var list<mixed> */
    private array $bodies = [];

    public function testASearchReturnsReadableToolkitsAndSkipsDeprecatedOnes(): void
    {
        $directory = new ComposioToolkitDirectory($this->client([
            'items' => [
                ['slug' => 'GMAIL', 'name' => 'Gmail', 'no_auth' => false, 'composio_managed_auth_schemes' => ['OAUTH2'],
                    'meta' => ['description' => 'Mail by Google', 'logo' => 'https://logos.composio.dev/api/gmail', 'tools_count' => 61, 'categories' => [['name' => 'Email']]]],
                ['slug' => 'oldmail', 'name' => 'Old mail', 'deprecated' => ['is_deprecated' => true], 'meta' => []],
                ['slug' => 'evil', 'name' => 'Evil', 'meta' => ['logo' => 'https://attacker.example/x.svg']],
            ],
            'next_cursor' => 'abc',
            'total_items' => 1562,
        ]));

        $page = $directory->search('  mail ', null);

        self::assertSame('limit=24&search=mail', $this->queries[0]);
        self::assertSame(1562, $page['total']);
        self::assertSame('abc', $page['next_cursor']);
        self::assertSame(['gmail', 'evil'], array_column($page['items'], 'slug'));
        self::assertSame(['slug' => 'gmail', 'name' => 'Gmail', 'description' => 'Mail by Google', 'logo' => 'https://logos.composio.dev/api/gmail',
            'category' => 'Email', 'actions' => 61, 'managed' => true, 'no_auth' => false], $page['items'][0]);
        // Only Composio's logo host is ever put in an <img>.
        self::assertNull($page['items'][1]['logo']);
    }

    public function testTheNextPageFollowsTheCursor(): void
    {
        $directory = new ComposioToolkitDirectory($this->client(['items' => []]));

        $page = $directory->search('', 'next page');

        self::assertSame('limit=24&sort_by=usage&cursor=next%20page', $this->queries[0]);
        self::assertNull($page['next_cursor']);
    }

    public function testASearchTooShortForComposioAsksNothing(): void
    {
        $page = (new ComposioToolkitDirectory($this->client(['items' => [['slug' => 'x']]])))->search('no');

        self::assertSame([], $page['items']);
        self::assertSame([], $this->queries);
    }

    public function testAShelfIsACategoryMostUsedFirst(): void
    {
        (new ComposioToolkitDirectory($this->client(['items' => []])))->search('', null, 'scheduling-&-booking');

        self::assertSame('limit=24&sort_by=usage&category=scheduling-%26-booking', $this->queries[0]);
    }

    public function testAnEnabledAuthConfigurationComesFirst(): void
    {
        $directory = new ComposioToolkitDirectory($this->client(['items' => [
            ['id' => 'ac_old', 'name' => 'Old', 'status' => 'DISABLED'],
            ['id' => 'ac_live', 'name' => 'Live', 'status' => 'ENABLED', 'is_composio_managed' => true],
        ]]));

        $configs = $directory->authConfigs('GMAIL');

        self::assertSame('limit=20&toolkit_slug=gmail', $this->queries[0]);
        self::assertSame(['ac_live', 'ac_old'], array_column($configs, 'id'));
        self::assertTrue($configs[0]['managed']);
    }

    public function testComposioCreatesItsManagedAuthConfiguration(): void
    {
        $directory = new ComposioToolkitDirectory($this->client(['toolkit' => ['slug' => 'notion'], 'auth_config' => ['id' => 'ac_new', 'is_composio_managed' => true]]));

        self::assertSame('ac_new', $directory->createManagedAuthConfig(' Notion '));
        self::assertSame('POST /api/v3/auth_configs', $this->requests[0]);
        self::assertSame(['toolkit' => ['slug' => 'notion'], 'auth_config' => ['type' => 'use_composio_managed_auth']], $this->bodies[0]);
    }

    public function testAnAnswerWithoutAnIdIsAFailure(): void
    {
        $this->expectException(\RuntimeException::class);
        (new ComposioToolkitDirectory($this->client(['auth_config' => []])))->createManagedAuthConfig('notion');
    }

    /** @param array<string,mixed> $body */
    private function client(array $body): ComposioClient
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use ($body): ResponseInterface {
                $this->queries[] = $request->getUri()->getQuery();
                $this->requests[] = $request->getMethod() . ' ' . $request->getUri()->getPath();
                $this->bodies[] = json_decode((string) $request->getBody(), true);
                $response = new Response('php://memory', 200);
                $response->getBody()->write((string) json_encode($body));
                $response->getBody()->rewind();

                return $response;
            }
        );

        return new ComposioClient($transport, new RequestFactory(), new StreamFactory(), 'secret-key');
    }
}
