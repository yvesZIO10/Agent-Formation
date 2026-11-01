<?php

declare(strict_types=1);

namespace Tests\Unit\ClientPresentation;

use ClientPresentation\Domain\Entities\ClientPresentationCommentEntity;
use PHPUnit\Framework\TestCase;

/** The points a client sends from the public page (e26) are kept inside the picture, with a remark, 8 at most. */
final class ClientPresentationAnnotationsTest extends TestCase
{
    public function testPointsAreKeptInsideThePictureWithTheirRemark(): void
    {
        $clean = ClientPresentationCommentEntity::cleanAnnotations([
            ['x' => 0.25, 'y' => 0.5, 'text' => '  Logo plus petit '],
            ['x' => -3, 'y' => 7, 't' => 3.456, 'text' => 'Fond orange'],
            ['x' => 0.5, 'y' => 0.5, 'text' => '   '],
            ['x' => 'left', 'y' => 0.5, 'text' => 'Sans place'],
        ]);

        $this->assertSame([
            ['x' => 0.25, 'y' => 0.5, 't' => null, 'text' => 'Logo plus petit'],
            ['x' => 0.0, 'y' => 1.0, 't' => 3.46, 'text' => 'Fond orange'],
        ], $clean);
    }

    public function testEightPointsAtMostAndNothingIsNull(): void
    {
        $points = array_fill(0, 12, ['x' => 0.1, 'y' => 0.1, 'text' => 'Ici']);

        $this->assertCount(8, ClientPresentationCommentEntity::cleanAnnotations($points));
        $this->assertNull(ClientPresentationCommentEntity::cleanAnnotations([]));
        $this->assertNull(ClientPresentationCommentEntity::cleanAnnotations('1. ici'));
    }
}
