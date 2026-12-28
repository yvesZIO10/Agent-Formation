<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Assistant\Application\SopStudio;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

/** An answer cut at its longest length never says that the document was written. */
final class SopCutShortTest extends ConversationTestCase
{
    public function testACutAnswerSaysThatNothingWasWritten(): void
    {
        $created = $this->request('POST', "/api/workspaces/{$this->a->id()}/knowledge/sop", $this->a->creator, ['title' => 'Clôture de caisse']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $id = $this->json($created)['data']['id'];

        $usage = ['input_tokens' => 10, 'output_tokens' => 5];
        file_put_contents(self::$stateFile, json_encode(['answers' => [
            ['id' => 'm1', 'content' => [['type' => 'tool_use', 'id' => 'tu_1', 'name' => 'search_company_knowledge', 'json' => '{"query":"caisse"}']],
                'stop_reason' => 'tool_use', 'usage' => $usage],
            ['id' => 'm2', 'content' => [['type' => 'tool_use', 'id' => 'tu_2', 'name' => 'replace_sop_document', 'json' => '{"markdown":"# Clô']],
                'stop_reason' => 'max_tokens', 'usage' => $usage],
        ]]));

        $workspace = $this->em()->find(WorkspaceEntity::class, new Id($this->a->id()));
        $user = $this->em()->find($this->a->creator::class, $this->a->creator->getId());
        $said = $this->service(SopStudio::class)->interviewTurn($workspace, $user, $id, 'Rédige la procédure.');

        self::assertSame(['search_company_knowledge'], array_column($said['ops'], 'tool'));
        self::assertSame('', $said['sop']['draft_markdown']);
        self::assertStringNotContainsString("J'ai mis à jour", $said['reply']);
        self::assertStringContainsString("Je n'ai rien changé dans le document.", $said['reply']);
        self::assertStringContainsString("s'est arrêtée avant la fin", $said['reply']);
    }
}
