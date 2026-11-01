<?php

declare(strict_types=1);

namespace Tests\Unit\Category;

use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\ValueObjects\Name;
use Category\Domain\Entities\CategoryEntity;
use Category\Domain\Exceptions\CategoryTargetRequiredException;
use Category\Domain\Target;
use Category\Domain\ValueObjects\Title;
use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\AssistantResource;
use Presentation\Resources\Api\CategoryResource;

final class CategoryTargetTest extends TestCase
{
    public function testLegacyDefaultsKeepCategoriesAvailableForPromptKit(): void
    {
        $category = new CategoryEntity(new Title('Writing'));

        self::assertTrue($category->isForPromptKit());
        self::assertFalse($category->isForAssistants());
        self::assertTrue($category->supports(Target::PROMPTKIT));
        self::assertFalse($category->supports(Target::ASSISTANTS));
    }

    public function testCategoryCanTargetAssistantsOrBothProducts(): void
    {
        $assistants = new CategoryEntity(
            new Title('Sales'),
            targets: ['assistants'],
        );
        $both = new CategoryEntity(
            new Title('Marketing'),
            targets: ['promptkit', 'assistants'],
        );

        self::assertTrue($assistants->supports(Target::ASSISTANTS));
        self::assertFalse($assistants->supports(Target::PROMPTKIT));
        self::assertTrue($both->supports(Target::ASSISTANTS));
        self::assertTrue($both->supports(Target::PROMPTKIT));
    }

    public function testCategoryRequiresAtLeastOneTarget(): void
    {
        $this->expectException(CategoryTargetRequiredException::class);

        new CategoryEntity(
            new Title('Invalid'),
            targets: [],
        );
    }

    public function testResourcesExposeTargetsAndAssistantCategory(): void
    {
        $category = new CategoryEntity(
            new Title('Customer success'),
            targets: ['assistants'],
        );
        $assistant = new AssistantEntity(new Name('Success assistant'));
        $assistant->setCategory($category);

        $categoryPayload = (new CategoryResource($category))->jsonSerialize();
        $assistantPayload = json_decode(
            json_encode(new AssistantResource($assistant), JSON_THROW_ON_ERROR),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        self::assertFalse($categoryPayload['is_for_promptkit']);
        self::assertTrue($categoryPayload['is_for_assistants']);
        self::assertSame(
            'Customer success',
            $assistantPayload['category']['title']
        );
    }
}
