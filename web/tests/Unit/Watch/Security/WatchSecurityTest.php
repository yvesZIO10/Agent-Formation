<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Security;

use Ai\Infrastructure\Services\WebResearch\DnsResolverInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\WorkFolderAccessControl;
use Psr\Log\AbstractLogger;
use Tests\Support\Fixtures;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Infrastructure\Security\SensitiveValueRedactor;
use Watch\Infrastructure\Security\WatchAccessPolicy;
use Watch\Infrastructure\Security\WatchAuditLogger;
use Watch\Infrastructure\Security\WatchFetchPolicy;
use Watch\Infrastructure\Security\WatchSecurityException;
use Watch\Infrastructure\Security\WatchUrlGuard;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WatchSecurityTest extends TestCase
{
    public function testWatchStrictlyInheritsFolderAccess(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace('owner-watch@example.test');
        [$outsider] = Fixtures::userAndWorkspace('outsider-watch@example.test');
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Private watch', $owner);
        $watch = new WatchEntity($workspace, $folder, $owner, 'Private', WatchMode::URL);
        $policy = new WatchAccessPolicy(new WorkFolderAccessControl());

        self::assertTrue($policy->canRead($owner, $watch));
        self::assertTrue($policy->canEdit($owner, $watch));
        self::assertFalse($policy->canRead($outsider, $watch));
        self::assertFalse($policy->canEdit($outsider, $watch));
        self::assertFalse($policy->canDelete($outsider, $watch));
    }

    public function testRejectsRedirectToPrivateDestination(): void
    {
        $resolver = $this->resolver([
            'public.example' => ['93.184.216.34'],
        ]);
        $guard = new WatchUrlGuard(new WebResearchUrlGuard($resolver));
        $initial = $guard->validate('https://public.example/article');

        $this->expectException(WebResearchRequestException::class);
        $guard->validateRedirect($initial, 'http://127.0.0.1/admin', 1);
    }

    public function testRejectsDnsRebindingBetweenValidationAndConnection(): void
    {
        $resolver = $this->resolver([
            'public.example' => ['93.184.216.34'],
        ]);
        $guard = new WatchUrlGuard(new WebResearchUrlGuard($resolver));
        $initial = $guard->validate('https://public.example/article');
        $resolver->records['public.example'] = ['93.184.216.35'];

        $this->expectException(WebResearchRequestException::class);
        $guard->revalidatePinned($initial);
    }

    public function testRejectsRedirectOverflow(): void
    {
        $guard = new WatchUrlGuard(new WebResearchUrlGuard($this->resolver([
            'public.example' => ['93.184.216.34'],
        ])));
        $initial = $guard->validate('https://public.example/article');

        $this->expectException(WebResearchRequestException::class);
        $guard->validateRedirect($initial, '/next', WatchUrlGuard::MAX_REDIRECTS + 1);
    }

    /** @dataProvider unsafeResponses */
    public function testRejectsUnsafeResponse(string $contentType, ?int $length): void
    {
        $this->expectException(WatchSecurityException::class);
        (new WatchFetchPolicy())->assertResponse($contentType, $length);
    }

    /** @return iterable<string,array{string,?int}> */
    public static function unsafeResponses(): iterable
    {
        yield 'executable' => ['application/octet-stream', 100];
        yield 'oversized' => ['text/html', WatchFetchPolicy::MAX_RESPONSE_BYTES + 1];
    }

    public function testAuditLoggerDropsSecretsAndRawContent(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace('audit-watch@example.test');
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Audit', $owner);
        $watch = new WatchEntity($workspace, $folder, $owner, 'Audit', WatchMode::URL);
        $logger = new class extends AbstractLogger {
            /** @var list<array{message:string,context:array<string,mixed>}> */
            public array $records = [];
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['message' => (string) $message, 'context' => $context];
            }
        };

        (new WatchAuditLogger($logger, new SensitiveValueRedactor()))->record('run.failed', $watch, $owner, [
            'run_id' => 'safe-run-id',
            'error_code' => 'provider_timeout',
            'api_key' => 'super-secret-key',
            'raw_content' => 'confidential page',
        ]);

        $encoded = json_encode($logger->records, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('safe-run-id', $encoded);
        self::assertStringNotContainsString('super-secret-key', $encoded);
        self::assertStringNotContainsString('confidential page', $encoded);
    }

    /** @param array<string,list<string>> $records */
    private function resolver(array $records): DnsResolverInterface
    {
        return new class ($records) implements DnsResolverInterface {
            /** @param array<string,list<string>> $records */
            public function __construct(public array $records)
            {
            }
            public function resolve(string $host): array
            {
                return $this->records[$host] ?? [];
            }
        };
    }
}
