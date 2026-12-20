<?php

declare(strict_types=1);

namespace Tests\Unit\Learning;

use Agent\Application\CloudBrowserSessions;
use InvalidArgumentException;
use Learning\Application\MirrorSandbox;
use PHPUnit\Framework\TestCase;

/**
 * The address a client gives the capture browser or the sandbox never names
 * the platform's own network, whichever way it is written.
 */
final class CaptureAddressTest extends TestCase
{
    private const INTERNAL = [
        'http://127.0.0.1/',
        'http://2130706433/',
        'http://[::1]/',
        'http://[::ffff:7f00:1]/',
        'http://[::7f00:1]/',
        'http://[64:ff9b::a9fe:a9fe]/latest/meta-data/',
        'http://169.254.169.254/latest/meta-data/',
        'http://100.100.100.200/latest/meta-data/',
        'http://10.0.0.5/',
        'http://metadata/computeMetadata/v1/',
        'http://db.internal/',
    ];

    public function testTheCloudBrowserRefusesEveryInternalForm(): void
    {
        foreach (self::INTERNAL as $url) {
            try {
                CloudBrowserSessions::extractDomain($url);
                self::fail("accepted: {$url}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame('example.com', CloudBrowserSessions::extractDomain('https://example.com/app'));
    }

    public function testTheSandboxRefusesEveryInternalForm(): void
    {
        foreach (self::INTERNAL as $url) {
            try {
                MirrorSandbox::validatePublicUrl($url);
                self::fail("accepted: {$url}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame('https://example.com/app', MirrorSandbox::validatePublicUrl('https://example.com/app'));
    }
}
