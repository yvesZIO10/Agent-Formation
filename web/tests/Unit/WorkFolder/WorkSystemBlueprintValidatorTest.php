<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WorkFolder\Application\WorkSystems\BlockRegistry;
use WorkFolder\Application\WorkSystems\WorkSystemBlueprintValidator;

final class WorkSystemBlueprintValidatorTest extends TestCase
{
    public function testNormalizesUngroupedTaskIntoDefaultPhase(): void
    {
        $blueprint = $this->validator()->validate([
            'title' => 'Client onboarding',
            'root' => [
                'name' => 'Client onboarding system',
            ],
            'blocks' => [
                [
                    'key' => 'kickoff',
                    'type' => BlockRegistry::TASK,
                    'title' => 'Run kickoff',
                    'description' => 'Prepare and run the kickoff meeting.',
                ],
            ],
        ]);

        self::assertSame(WorkSystemBlueprintValidator::VERSION, $blueprint['version']);
        self::assertSame(BlockRegistry::SYSTEM_ROOT, $blueprint['root']['type']);
        self::assertSame(BlockRegistry::PHASE, $blueprint['blocks'][0]['type']);
        self::assertSame('general_phase', $blueprint['blocks'][0]['key']);
        self::assertSame('general_phase', $blueprint['blocks'][1]['parent_key']);
    }

    public function testKeepsValidPhaseParentForTaskAndNote(): void
    {
        $blueprint = $this->validator()->validate([
            'title' => 'Legal case system',
            'blocks' => [
                [
                    'key' => 'intake',
                    'type' => BlockRegistry::PHASE,
                    'title' => 'Intake',
                ],
                [
                    'key' => 'collect_docs',
                    'type' => BlockRegistry::TASK,
                    'title' => 'Collect documents',
                    'parent_key' => 'intake',
                ],
                [
                    'key' => 'strategy',
                    'type' => BlockRegistry::NOTE,
                    'title' => 'Strategy notes',
                    'parent_key' => 'intake',
                ],
            ],
        ]);

        self::assertSame('intake', $blueprint['blocks'][1]['parent_key']);
        self::assertSame('intake', $blueprint['blocks'][2]['parent_key']);
    }

    public function testAParentNamedByThePhaseTitleJoinsThatPhase(): void
    {
        // L'agent a écrit parent_key « Recette agent », sans clé de phase (17/09).
        $blueprint = $this->validator()->validate([
            'title' => 'Mise à jour',
            'blocks' => [
                ['type' => BlockRegistry::PHASE, 'title' => 'Recette agent'],
                ['type' => BlockRegistry::TASK, 'title' => 'Relance 2', 'parent_key' => 'recette AGENT'],
            ],
        ]);

        self::assertCount(2, $blueprint['blocks']);
        self::assertSame($blueprint['blocks'][0]['key'], $blueprint['blocks'][1]['parent_key']);
    }

    public function testRejectsUnknownBlockTypes(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->validator()->validate([
            'title' => 'Unknown system',
            'blocks' => [
                [
                    'type' => 'made_up_block',
                    'title' => 'Unsupported',
                ],
            ],
        ]);
    }

    public function testRejectsUnknownBlueprintVersion(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->validator()->validate([
            'version' => 'work_system.blueprint.v9',
            'title' => 'Future system',
            'blocks' => [],
        ]);
    }

    public function testNestedPhasesComeParentFirstAndStopAtThreeLevels(): void
    {
        $blueprint = $this->validator()->validate([
            'title' => 'Film',
            'blocks' => [
                ['key' => 'rushes', 'type' => 'phase', 'title' => 'Rushes', 'parent_key' => 'shoot'],
                ['key' => 'cam', 'type' => 'phase', 'title' => 'Camera A', 'parent_key' => 'rushes'],
                ['key' => 'shoot', 'type' => 'phase', 'title' => 'Shoot', 'parent_key' => 'production'],
                ['key' => 'production', 'type' => 'phase', 'title' => 'Production'],
                ['key' => 'edit', 'type' => 'phase', 'title' => 'Edit', 'parent_key' => 'Production'],
                ['key' => 'loop_a', 'type' => 'phase', 'title' => 'Loop A', 'parent_key' => 'loop_b'],
                ['key' => 'loop_b', 'type' => 'phase', 'title' => 'Loop B', 'parent_key' => 'loop_a'],
                ['key' => 'self', 'type' => 'phase', 'title' => 'Self', 'parent_key' => 'self'],
                ['key' => 'check', 'type' => 'task', 'title' => 'Check focus', 'parent_key' => 'cam'],
            ],
        ]);

        $parents = [];
        foreach ($blueprint['blocks'] as $block) {
            $parents[$block['key']] = $block['parent_key'];
        }
        $order = array_keys($parents);

        // Parents first, children right after them.
        self::assertSame(['production', 'shoot', 'rushes'], array_slice($order, 0, 3));
        self::assertLessThan(array_search('cam', $order, true), array_search('rushes', $order, true));
        // A parent named by its title still nests the phase.
        self::assertSame('production', $parents['edit']);
        // Production > Shoot > Rushes is the deepest; Camera A hangs under Shoot.
        self::assertSame('shoot', $parents['rushes']);
        self::assertSame('shoot', $parents['cam']);
        // Cycles and self-parents end up under the client.
        self::assertSame('', $parents['loop_a']);
        self::assertSame('', $parents['loop_b']);
        self::assertSame('', $parents['self']);
        // A task keeps its most specific phase.
        self::assertSame('cam', $parents['check']);
    }

    private function validator(): WorkSystemBlueprintValidator
    {
        return new WorkSystemBlueprintValidator(new BlockRegistry());
    }
}
