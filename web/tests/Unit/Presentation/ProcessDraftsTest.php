<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\Services\ProcessDrafts;
use Presentation\Services\ProcessTemplates;
use ReflectionClass;

/** Trou n°13, lot 4: the AI's answer becomes a drawing the editor can save as it is. */
final class ProcessDraftsTest extends TestCase
{
    public function testTheAnswerBecomesAValidDrawingWithTheWorkspacesPositionsAndAgents(): void
    {
        $drafts = (new ReflectionClass(ProcessDrafts::class))->newInstanceWithoutConstructor();
        $positions = [['id' => 'pos-cp', 'name' => 'Chef de projet']];
        $agents = [['id' => 'agent-1', 'name' => 'Rédacteur']];
        $answer = ['name' => 'Signature', 'description' => 'Du contrat au lancement', 'steps' => [
            ['id' => 'open', 'type' => 'task', 'label' => 'Ouvrir le projet', 'position' => 'chef de projet', 'due_days' => 2],
            ['id' => 'plan', 'type' => 'agent', 'label' => 'Rédiger le planning', 'agent' => 'Rédacteur', 'instruction' => 'Un planning'],
            ['id' => 'ok', 'type' => 'approval', 'label' => 'Valider', 'position' => 'Directrice inventée', 'no' => 'plan'],
            ['id' => 'odd', 'type' => 'teleport', 'label' => 'Inconnu'],
            ['id' => 'tell', 'type' => 'notify', 'label' => 'Prévenir le client', 'message' => 'C’est parti'],
        ]];

        $drawing = $drafts->shape($answer, $positions, $agents);

        $nodes = array_column($drawing['nodes'], null, 'label');
        self::assertSame(['type' => 'position', 'id' => 'pos-cp'], $nodes['Ouvrir le projet']['config']['who']);
        self::assertSame('agent-1', $nodes['Rédiger le planning']['config']['agent_id']);
        self::assertSame(['type' => 'launcher', 'id' => null], $nodes['Valider']['config']['who']);
        self::assertArrayNotHasKey('Inconnu', $nodes);
        $ports = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'] . ':' . $edge['port'], $drawing['edges']);
        self::assertContains('s2>s1:no', $ports);
        self::assertContains('s2>s4:yes', $ports);
        self::assertCount(6, ProcessTemplates::checked($drawing)['nodes']);
    }

    /** 27/10: the AI may draw a wait for an event of the folder, as the editor offers; an unknown one waits a day. */
    public function testTheAiMayDrawAWaitForAnEvent(): void
    {
        $drafts = (new ReflectionClass(ProcessDrafts::class))->newInstanceWithoutConstructor();
        $answer = ['name' => 'Compte rendu', 'steps' => [
            ['id' => 'meet', 'type' => 'wait', 'label' => 'Attendre la réunion', 'event' => 'meeting.transcribed'],
            ['id' => 'odd', 'type' => 'wait', 'label' => 'Attendre la pluie', 'event' => 'rain.started'],
        ]];

        $nodes = array_column($drafts->shape($answer, [], [])['nodes'], null, 'label');

        self::assertSame(['event' => 'meeting.transcribed'], $nodes['Attendre la réunion']['config']);
        self::assertSame(['days' => 1, 'hours' => 0], $nodes['Attendre la pluie']['config']);
    }
}
