<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Services\PublicationExpiryParser;
use Presentation\Validation\ValidationException;

/**
 * Reading the request body is where the publisher's unit tests could not
 * reach: they call the adapter directly, so an expiry lost between HTTP and
 * the adapter went unnoticed until the link was exercised for real.
 */
final class ResourcePublicationRequestTest extends TestCase
{
    public function testAnExpirySentAsJsonIsRead(): void
    {
        // A JSON body arrives here as an object, not an array. Testing the
        // shape with `is_array` dropped the expiry without a word.
        self::assertSame(
            '2027-01-15',
            $this->expiresAt((object) ['expires_at' => '2027-01-15T00:00:00Z'])?->format('Y-m-d'),
        );

        self::assertSame(
            '2027-01-15',
            $this->expiresAt(['expires_at' => '2027-01-15T00:00:00Z'])?->format('Y-m-d'),
        );
    }

    public function testNoExpiryMeansNoDeadline(): void
    {
        self::assertNull($this->expiresAt([]));
        self::assertNull($this->expiresAt(null));
        self::assertNull($this->expiresAt(['expires_at' => '']));
    }

    public function testAnUnreadableDateIsRefusedRatherThanIgnored(): void
    {
        $this->expectException(ValidationException::class);
        $this->expiresAt(['expires_at' => 'la semaine prochaine']);
    }

    private function expiresAt(mixed $body): ?\DateTimeImmutable
    {
        return (new PublicationExpiryParser())->parse(
            (new ServerRequest())->withParsedBody($body),
        );
    }
}
