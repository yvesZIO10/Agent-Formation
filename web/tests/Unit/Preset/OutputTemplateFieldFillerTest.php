<?php

declare(strict_types=1);

namespace Tests\Unit\Preset;

use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Token;
use Billing\Domain\ValueObjects\CreditCount;
use Generator;
use PHPUnit\Framework\TestCase;
use Preset\Application\Services\OutputTemplateFieldFiller;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use Tests\Support\Fixtures;

final class OutputTemplateFieldFillerTest extends TestCase
{
    public function testItAsksNothingWhenTheDataAlreadyCoversTheTemplate(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');

        $data = [
            'scalars' => ['client_name' => 'Acme'],
            'collections' => ['line_items' => [['label' => 'Audit']]],
        ];

        $filled = $this->filler($factory)->fill(
            $workspace,
            [
                'fields' => ['client_name'],
                'collections' => ['line_items' => ['label']],
            ],
            $data,
            'Any document.'
        );

        self::assertSame($data, $filled);
    }

    public function testItReadsTheMissingFieldsOutOfTheDocument(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $prompt = null;

        $answer = json_encode([
            'fields' => ['signed_at' => '14 mars 2026', 'client_name' => 'Ignored'],
            'collections' => [
                'line_items' => [
                    ['label' => 'Audit', 'amount' => '1200'],
                    ['label' => '', 'amount' => ''],
                ],
            ],
        ]);

        $filled = $this->filler(
            $this->factoryAnswering("Here you go:\n" . $answer, $prompt)
        )->fill(
            $workspace,
            [
                'fields' => ['client_name', 'signed_at'],
                'collections' => ['line_items' => ['label', 'amount']],
            ],
            ['scalars' => ['client_name' => 'Acme'], 'collections' => []],
            'Signé le 14 mars 2026.'
        );

        // A value the form already carried is never overwritten, even when the
        // model volunteers one.
        self::assertSame('Acme', $filled['scalars']['client_name']);
        self::assertSame('14 mars 2026', $filled['scalars']['signed_at']);

        // Empty rows are dropped rather than printed as blank lines.
        self::assertSame(
            [['label' => 'Audit', 'amount' => '1200']],
            $filled['collections']['line_items']
        );

        self::assertStringContainsString('Signé le 14 mars 2026.', (string) $prompt);
        self::assertStringContainsString('"signed_at"', (string) $prompt);
    }

    public function testItTellsTheModelTheRoomEachSlotHas(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $prompt = null;

        $this->filler($this->factoryAnswering('{"fields": {}}', $prompt))->fill(
            $workspace,
            ['fields' => ['type_concept'], 'collections' => [], 'limits' => ['type_concept' => 30]],
            ['scalars' => [], 'collections' => []],
            'Un concept.'
        );

        self::assertStringContainsString('type_concept: 30', (string) $prompt);
    }

    public function testTheExportSurvivesAnUnusableAnswer(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $prompt = null;

        $data = ['scalars' => ['client_name' => 'Acme'], 'collections' => []];

        $filled = $this->filler(
            $this->factoryAnswering('I am afraid I cannot do that.', $prompt)
        )->fill(
            $workspace,
            ['fields' => ['client_name', 'signed_at'], 'collections' => []],
            $data,
            'Any document.'
        );

        // The document exists and was paid for; empty places beat a failure.
        self::assertSame($data, $filled);
    }

    public function testWhatStillOverflowsKeepsTheWholeWordsThatFit(): void
    {
        self::assertSame('Micro-influenceurs', OutputTemplateFieldFiller::fit('Micro-influenceurs Food', 22));
        self::assertSame('LinkedIn, FB', OutputTemplateFieldFiller::fit('LinkedIn, FB, WA', 15));
        // Never ends on a small word or a separator.
        self::assertSame('pause', OutputTemplateFieldFiller::fit('pause avec une boisson', 15));
        self::assertSame('Brief', OutputTemplateFieldFiller::fit('Brief d’été', 8));
        // Nothing to cut at: left to the template's filter.
        self::assertSame('Anticonstitutionnellement', OutputTemplateFieldFiller::fit('Anticonstitutionnellement', 10));
        self::assertSame('court', OutputTemplateFieldFiller::fit('court', 10));
    }

    public function testAnAnswerMissingItsLastBraceIsStillRead(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $prompts = [];

        $filled = $this->filler($this->factoryAnsweringInTurn([
            "{\n  \"fields\": {\n    \"signed_at\": \"14 mars 2026\"\n}",
        ], $prompts))->fill(
            $workspace,
            ['fields' => ['signed_at'], 'collections' => []],
            ['scalars' => [], 'collections' => []],
            'Signé le 14 mars 2026.'
        );

        self::assertSame('14 mars 2026', $filled['scalars']['signed_at']);
        self::assertCount(1, $prompts);
    }

    public function testAnUnusableAnswerIsAskedOnceMore(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $prompts = [];

        $filled = $this->filler($this->factoryAnsweringInTurn([
            '{"fields": {"signed_at": "14 mars',
            '{"fields": {"signed_at": "14 mars 2026"}}',
        ], $prompts))->fill(
            $workspace,
            ['fields' => ['signed_at'], 'collections' => []],
            ['scalars' => [], 'collections' => []],
            'Signé le 14 mars 2026.'
        );

        self::assertSame('14 mars 2026', $filled['scalars']['signed_at']);
        self::assertCount(2, $prompts);
    }

    public function testItAsksAgainForTheGapsAndShortensWhatOverflows(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $prompts = [];

        $filled = $this->filler($this->factoryAnsweringInTurn([
            '{"fields": {"ambition": "super-app financière de toute la jeunesse ivoirienne", "canal": "", "lien": "Lien : kalo.ci"}}',
            '{"fields": {"canal": "YouTube, Instagram, LinkedIn"}}',
            '{"fields": {"ambition": "devenir la super-app des jeunes", "canal": "YT, IG, LinkedIn"}}',
            '{"fields": {"canal": "YT, IG, LI"}}',
        ], $prompts))->fill(
            $workspace,
            [
                'fields' => ['marque', 'ambition', 'canal', 'lien'],
                'collections' => [],
                'limits' => ['marque' => 5, 'ambition' => 40, 'canal' => 15],
                'contexts' => ['ambition' => '${marque} SOUHAITE ${ambition}', 'lien' => 'Lien : ${lien}'],
            ],
            ['scalars' => ['marque' => 'Kalo SA'], 'collections' => []],
            'Kalo veut devenir la super-app des jeunes, sur YouTube, Instagram et LinkedIn.'
        );

        // The first answer left « canal » empty: asked again, alone.
        self::assertStringContainsString('"canal"', $prompts[1]);
        self::assertStringNotContainsString('"ambition": "…"', $prompts[1]);

        // The model sees the sentence a value is printed in, when writing and when shortening.
        self::assertStringContainsString('ambition: « ${marque} SOUHAITE ${ambition} »', $prompts[0]);
        self::assertStringContainsString('SOUHAITE', $prompts[2]);

        // A rewrite still too long is asked again, starting from that closer try.
        self::assertStringContainsString('"text": "YT, IG, LinkedIn"', $prompts[3]);
        self::assertSame('devenir la super-app des jeunes', $filled['scalars']['ambition']);
        self::assertSame('YT, IG, LI', $filled['scalars']['canal']);

        // The label the layout already prints is not printed twice.
        self::assertSame('kalo.ci', $filled['scalars']['lien']);

        // The person's own answer is never rewritten, even when too long for its slot.
        self::assertSame('Kalo SA', $filled['scalars']['marque']);
        self::assertStringNotContainsString('Kalo SA', $prompts[2]);
    }

    /**
     * @param array<int,string> $answers
     * @param array<int,string> $prompts
     */
    private function factoryAnsweringInTurn(array $answers, array &$prompts): AiServiceFactoryInterface
    {
        $completion = $this->createMock(CompletionServiceInterface::class);
        $completion
            ->method('generateCompletion')
            ->willReturnCallback(function ($model, array $params) use (&$answers, &$prompts): Generator {
                $prompts[] = $params['prompt'];
                $answer = (string) array_shift($answers);

                return (function () use ($answer): Generator {
                    yield new Chunk(new Token($answer));

                    return new CreditCount(1);
                })();
            });

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($completion);

        return $factory;
    }

    private function factoryAnswering(string $answer, ?string &$prompt): AiServiceFactoryInterface
    {
        $completion = $this->createMock(CompletionServiceInterface::class);
        $completion
            ->method('generateCompletion')
            ->willReturnCallback(function ($model, array $params) use ($answer, &$prompt): Generator {
                $prompt = $params['prompt'];

                return (function () use ($answer): Generator {
                    yield new Chunk(new Token($answer));

                    return new CreditCount(1);
                })();
            });

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($completion);

        return $factory;
    }

    private function filler(AiServiceFactoryInterface $factory): OutputTemplateFieldFiller
    {
        $access = $this->createMock(WorkspaceModelAccessService::class);
        $access->method('isAccessible')->willReturn(true);
        $access->method('getAccessibleKeys')->willReturn(['test-model']);

        return new OutputTemplateFieldFiller(
            $factory,
            $access,
            $this->createMock(EventDispatcherInterface::class),
        );
    }
}
