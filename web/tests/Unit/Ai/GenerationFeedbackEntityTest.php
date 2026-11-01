<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\GenerationFeedbackContextFactory;
use Ai\Domain\Entities\GenerationFeedbackEntity;
use Ai\Domain\ValueObjects\GenerationFeedbackCategory;
use Ai\Domain\ValueObjects\GenerationFeedbackSentiment;
use Ai\Domain\ValueObjects\GenerationFeedbackStatus;
use Ai\Domain\ValueObjects\GenerationFeedbackSurface;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\State;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Presentation\Resources\Admin\Api\GenerationFeedbackResource;
use Tests\Support\Fixtures;

final class GenerationFeedbackEntityTest extends TestCase
{
    public function testItStoresOnlyTheTreatableTechnicalSnapshot(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $image = Fixtures::image($workspace, $user, 'Feedback image');
        $image->setState(State::FAILED);

        $feedback = new GenerationFeedbackEntity(
            $image,
            $user,
            GenerationFeedbackSentiment::PROBLEM,
            GenerationFeedbackCategory::VISUAL_ARTIFACT,
            GenerationFeedbackSurface::IMAGINE,
            ItemType::IMAGE,
            '4.1.1',
            'test-image-model',
            'GENERATION_FAILED',
            State::FAILED,
            '  Un visage est déformé.  ',
        );

        self::assertSame('Un visage est déformé.', $feedback->getComment());
        self::assertSame('generation_failed', $feedback->getErrorCode());
        self::assertSame('test-image-model', $feedback->getModel());
        self::assertSame(GenerationFeedbackStatus::NEW, $feedback->getStatus());

        $payload = (new GenerationFeedbackResource($feedback))->jsonSerialize();
        self::assertArrayHasKey('ui_version', $payload);
        self::assertArrayHasKey('assignee', $payload);
        self::assertArrayNotHasKey('prompt', $payload);
        self::assertArrayNotHasKey('output_url', $payload);
        self::assertArrayNotHasKey('provider_id', $payload);
    }

    public function testUserUpdateReopensFeedbackAndKeepsCommentBounded(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $image = Fixtures::image($workspace, $user, 'Feedback image');
        $image->setState(State::COMPLETED);

        $feedback = new GenerationFeedbackEntity(
            $image,
            $user,
            GenerationFeedbackSentiment::USEFUL,
            GenerationFeedbackCategory::RESULT_QUALITY,
            GenerationFeedbackSurface::IMAGINE,
            ItemType::IMAGE,
            '4.1.1',
            'test-image-model',
            null,
            State::COMPLETED,
        );
        $feedback->triage(GenerationFeedbackStatus::RESOLVED, $user);
        $feedback->updateFromUser(
            GenerationFeedbackSentiment::PROBLEM,
            GenerationFeedbackCategory::OTHER,
            GenerationFeedbackSurface::IMAGINE,
            State::COMPLETED,
            'not a safe code',
            str_repeat('a', GenerationFeedbackEntity::MAX_COMMENT_LENGTH + 20),
        );

        self::assertSame(GenerationFeedbackStatus::NEW, $feedback->getStatus());
        self::assertSame(GenerationFeedbackEntity::MAX_COMMENT_LENGTH, mb_strlen((string) $feedback->getComment()));
        self::assertNull($feedback->getErrorCode());
    }

    public function testContextRejectsPrematureAndMismatchedFeedback(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $image = Fixtures::image($workspace, $user, 'Feedback image');
        $context = new GenerationFeedbackContextFactory();

        try {
            $context->resultType($image);
            self::fail('Draft results must not accept feedback.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $image->setState(State::COMPLETED);
        self::assertSame(ItemType::IMAGE, $context->resultType($image));
        self::assertSame('output_missing', $context->safeErrorCode($image));

        $this->expectException(InvalidArgumentException::class);
        $context->assertSurfaceSupports(GenerationFeedbackSurface::VIDEO, ItemType::IMAGE);
    }
}
