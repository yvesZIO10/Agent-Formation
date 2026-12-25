<?php

declare(strict_types=1);

namespace Tests\Unit\Conversation;

use Conversation\Application\ConversationTool;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\ToolRefusal;
use Conversation\Domain\Entities\ConversationEntity;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\AbstractLogger;
use ReflectionClass;
use RuntimeException;
use Shared\Domain\ProviderNames;
use Throwable;
use TypeError;
use User\Domain\Entities\UserEntity;

/** What the agent reads of a tool that failed: our words, never a path nor a query, which the log keeps. */
final class ToolFailureTest extends TestCase
{
    public function testTheWordsOfATool(): void
    {
        self::assertSame(['error' => 'Ce cours est déjà publié.'], ConversationToolbox::failure('x', new RuntimeException('Ce cours est déjà publié.'), null));
        self::assertSame(['error' => 'La page est fermée. Relis-la.', 'shown' => 'La page est fermée.'], ConversationToolbox::failure('x', new ToolRefusal('La page est fermée.', 'Relis-la.'), null));
        self::assertSame(ProviderNames::NEUTRAL, ConversationToolbox::failure('x', new RuntimeException('OpenAI a répondu 500.'), null)['error']);
    }

    public function testWhatBrokeInsideIsForTheLog(): void
    {
        $log = new class () extends AbstractLogger {
            /** @var list<array{0:string,1:array<string,mixed>}> */
            public array $kept = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->kept[] = [(string) $message, $context];
            }
        };
        $network = new class ('cURL error 28: Failed to connect to 10.0.0.4 port 8333') extends RuntimeException implements ClientExceptionInterface {
        };
        foreach ([new TypeError('called in /var/www/html/src/A.php'), $this->fromALibrary(), $network] as $broken) {
            $said = ConversationToolbox::failure('read_course', $broken, $log);
            self::assertStringStartsWith('Une panne interne', $said['error']);
            self::assertSame('Une panne interne a empêché cette action.', $said['shown'] ?? null);
            self::assertSame(['tool' => 'read_course', 'exception' => $broken], array_last($log->kept)[1]);
        }
        self::assertCount(3, $log->kept);
    }

    /** What only looks is done by a helper too, and again after a cut. */
    public function testATrackerOfVersionsOnlyLooksWhenItIsToldNothing(): void
    {
        $toolbox = new ConversationToolbox();
        self::assertTrue($toolbox->isReadOnly('check_software_updates', ['new_version' => ' ', 'launch_check' => false]));
        self::assertFalse($toolbox->isReadOnly('check_software_updates', ['new_version' => '2026.1']));
        self::assertFalse($toolbox->isReadOnly('check_software_updates', ['launch_check' => true]));
    }

    /** Haiku 5.5 writes one list in ten as text, and breaks it: the correction was dropped, and said to change nothing (25/12). */
    public function testAListNobodyCanReadIsToldWithItsShape(): void
    {
        $toolbox = new ConversationToolbox([new class () implements ConversationTool {
            public function name(): string
            {
                return 'fix';
            }

            public function definition(): array
            {
                $edit = ['old_text' => ['type' => 'string'], 'new_text' => ['type' => 'string'], 'all' => ['type' => 'boolean']];

                return ['name' => 'fix', 'input_schema' => ['type' => 'object', 'properties' => [
                    'id' => ['type' => 'string'],
                    'edits' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => $edit, 'required' => ['old_text', 'new_text']]],
                ]]];
            }

            public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
            {
                return $input;
            }
        }]);
        $thread = (new ReflectionClass(ConversationEntity::class))->newInstanceWithoutConstructor();
        $edits = [['old_text' => 'mardi', 'new_text' => 'jeudi']];

        $asText = $toolbox->read('fix', ['id' => '[7]', 'edits' => json_encode($edits)]);
        self::assertSame(['id' => '[7]', 'edits' => $edits], $asText, 'a list in quotes is read, a text that looks like one stays');
        self::assertSame([$asText, null], $toolbox->shown('fix', $thread, $asText));

        $broken = $toolbox->read('fix', ['id' => '7', 'edits' => '[{"old_text">mardi', 'new_text' => 'jeudi']);
        self::assertSame("Rien n'a été fait : « edits » n'est pas du JSON lisible. Refais l'appel avec cette forme : {\"edits\":[{\"old_text\":\"…\",\"new_text\":\"…\"}]}.", $toolbox->shown('fix', $thread, $broken)[1]);
        self::assertSame(['x' => '[1'], $toolbox->read('unknown', ['x' => '[1']));
    }

    private function fromALibrary(): Throwable
    {
        try {
            (new \Doctrine\DBAL\Types\TypeRegistry())->get('nowhere');
        } catch (Throwable $thrown) {
            return $thrown;
        }
        self::fail('It throws.');
    }
}
