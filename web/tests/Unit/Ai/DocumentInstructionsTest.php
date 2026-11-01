<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\DocumentInstructions;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** What the AI follows in a document: the page's instructions, then its client folder's (e13). */
final class DocumentInstructionsTest extends TestCase
{
    public function testThePageComesFirstThenTheFoldersInstructionsAndKit(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Dunia', $user);
        $folder->setBrandKit(['instructions' => 'Ne jamais promettre de prix.', 'tagline' => 'Dunia, l’éveil des sens', 'tone' => 'Chaleureux']);
        $document = Fixtures::document($workspace, $user, 'Script');
        $document->setWorkFolder($folder);
        $document->setEditorValue(['blocks' => [
            ['id' => 'i', 'type' => 'instructions', 'data' => ['text' => 'Tutoie le lecteur.']],
            ['id' => 'p', 'type' => 'paragraph', 'data' => ['text' => 'Le script.']],
        ]]);

        $instructions = (new DocumentInstructions())->of($document);
        self::assertSame('Tutoie le lecteur.', $instructions['page']);
        self::assertSame("Ne jamais promettre de prix.\nTone: Chaleureux\nSignature: « Dunia, l’éveil des sens »", $instructions['folder']);

        $prompt = (new DocumentInstructions())->prompt($document);
        self::assertLessThan(strpos($prompt, 'Ne jamais'), strpos($prompt, 'Tutoie'));
        self::assertStringContainsString('« Dunia »', $prompt);

        // A folder without instructions or kit adds nothing.
        $plain = Fixtures::document($workspace, $user, 'Note');
        self::assertSame('', (new DocumentInstructions())->prompt($plain));
    }
}
