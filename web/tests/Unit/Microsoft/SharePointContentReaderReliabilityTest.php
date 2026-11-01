<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Microsoft\Application\Graph\GraphAccessTokenProviderInterface;
use Microsoft\Application\Graph\GraphCapabilityGateInterface;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Import\SharePointImportRetryableException;
use Microsoft\Application\Security\SensitiveTokenLease;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointItem;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Infrastructure\Graph\GraphUrlPolicy;
use Microsoft\Infrastructure\Import\GraphSharePointContentReader;
use Microsoft\Infrastructure\Import\SharePointDownloadUrlPolicy;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\Name;

final class SharePointContentReaderReliabilityTest extends TestCase
{
    public function testInitialTransportFailureIsRetryable(): void
    {
        $http = new MockHttpClient(static function (): never { throw new TransportException('Connection reset.'); });
        [$reader, $binding, $context] = $this->fixture($http);
        try {
            $reader->download($context, $binding, 'file', 'etag', 1024);
            self::fail('A transport failure must propagate.');
        } catch (SharePointImportRetryableException $error) {
            self::assertSame('GRAPH_UNAVAILABLE', $error->publicCode);
        }
    }

    /** @dataProvider retryStatuses */
    public function testInitialTransientStatusPreservesReasonAndRetryAfter(int $status, string $expected): void
    {
        [$reader, $binding, $context] = $this->fixture(new MockHttpClient(
            new MockResponse('', ['http_code' => $status, 'response_headers' => ['Retry-After: 120']]),
        ));
        try {
            $reader->download($context, $binding, 'file', 'etag', 1024);
            self::fail('A transient status must propagate.');
        } catch (SharePointImportRetryableException $error) {
            self::assertSame($expected, $error->publicCode);
            self::assertSame(120, $error->retryAfterSeconds);
        }
    }

    public static function retryStatuses(): iterable
    {
        yield 'throttle' => [429, 'GRAPH_THROTTLED'];
        yield 'outage' => [503, 'GRAPH_UNAVAILABLE'];
    }

    public function testDownloadChecksBindingBoundaryAndDoesNotForwardBearerToDownloadHost(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$url, $options];
            return count($requests) === 1
                ? new MockResponse('', ['http_code' => 302, 'response_headers' => ['location: https://tenant.sharepoint.com/content/file']])
                : new MockResponse('Document content.', ['http_code' => 200]);
        });
        [$reader, $binding, $context, $browser] = $this->fixture($http);
        $browser->expects(self::never())->method('item');
        $browser->expects(self::once())->method('itemWithinRoot')->with($context, $binding->getDrive(), 'file', 'binding-root')
            ->willReturn(new SharePointItem('file', 'file.txt', false, 17, 'etag', null, null,
                'https://tenant.sharepoint.com/sites/team/file.txt', 'binding-root', 'text/plain'));

        $download = $reader->download($context, $binding, 'file', 'etag', 1024);
        try {
            self::assertSame('Document content.', file_get_contents($download->privatePath));
            self::assertSame(hash('sha256', 'Document content.'), $download->sha256);
            self::assertSame(17, $download->bytes);
            self::assertArrayHasKey('authorization', $requests[0][1]['normalized_headers']);
            self::assertArrayNotHasKey('authorization', $requests[1][1]['normalized_headers']);
            self::assertSame(0, $requests[1][1]['max_redirects']);
        } finally {
            unlink($download->privatePath);
        }
    }

    public function testStreamTimeoutIsRetryableAndRemovesPartialQuarantine(): void
    {
        $before = glob((new \Shared\Infrastructure\FileSystem\SafeFileRemover())->temporaryDirectory() . '/avatawork-sp-*') ?: [];
        $body = (static function (): \Generator {
            yield 'Partial document.';
            yield '';
        })();
        $http = new MockHttpClient([
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['location: https://tenant.sharepoint.com/content/file']]),
            new MockResponse($body, ['http_code' => 200]),
        ]);
        [$reader, $binding, $context] = $this->fixture($http);
        try {
            $reader->download($context, $binding, 'file', 'etag', 1024);
            self::fail('A timed-out stream must be retriable.');
        } catch (SharePointImportRetryableException $error) {
            self::assertSame('GRAPH_TIMEOUT', $error->publicCode);
            self::assertSame($before, glob((new \Shared\Infrastructure\FileSystem\SafeFileRemover())->temporaryDirectory() . '/avatawork-sp-*') ?: []);
        }
    }

    private function fixture(HttpClientInterface $http): array
    {
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $workspace = $owner->createWorkspace(new Name('Enterprise'));
        $context = new GraphSecurityContext($workspace->getId(), new Id(),
            new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'),
            new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc'), GraphAccessMode::SERVICE, 'test');
        $drive = $this->createMock(SharePointDriveSelectionEntity::class);
        $drive->method('getDriveId')->willReturn('drive-id');
        $site = $this->createMock(SharePointSiteConnectionEntity::class);
        $site->method('getHostname')->willReturn('tenant.sharepoint.com');
        $binding = $this->createMock(SharePointBindingEntity::class);
        $binding->method('getWorkspace')->willReturn($workspace);
        $binding->method('getDrive')->willReturn($drive);
        $binding->method('getSite')->willReturn($site);
        $binding->method('getFolderItemId')->willReturn('binding-root');
        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->method('itemWithinRoot')->willReturn(new SharePointItem('file', 'file.txt', false, 17,
            'etag', null, null, 'https://tenant.sharepoint.com/sites/team/file.txt', 'binding-root', 'text/plain'));
        $tokens = $this->createMock(GraphAccessTokenProviderInterface::class);
        $tokens->method('tokenFor')->willReturnCallback(static fn() => new SensitiveTokenLease('test-only-token'));
        return [new GraphSharePointContentReader($http, $tokens,
            $this->createMock(GraphCapabilityGateInterface::class), $browser,
            new GraphUrlPolicy(), new SharePointDownloadUrlPolicy()), $binding, $context, $browser];
    }
}
