<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Infrastructure\ClaudeRelay;
use Closure;
use Conversation\Application\ConversationEvents;
use Conversation\Application\ConversationTool;
use Conversation\Application\ConversationTurns;
use Conversation\Application\ConversationWorks;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Domain\Entities\ConversationToolCallEntity;
use Conversation\Domain\ValueObjects\MessageRole;
use Conversation\Domain\ValueObjects\MessageStatus;
use Conversation\Domain\ValueObjects\ToolCallStatus;
use Conversation\Infrastructure\AfterResponse;
use Doctrine\ORM\EntityManagerInterface;
use ReflectionProperty;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/** The processes around the agent, for a ConversationTestCase: the one that dies, the worker, the page of the creator. */
trait PlaysTheAgent
{
    protected function tearDown(): void
    {
        $this->listen(null);
        $this->dies();
        parent::tearDown();
    }

    /** A message whose request died before it carried anything. */
    private function asked(string $text): string
    {
        $id = $this->thread();
        self::assertSame(202, $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => $text])->getStatusCode());
        $this->dies();

        return $id;
    }

    /** The process ends with its response: what it had left to do after it is never done. */
    private function dies(): void
    {
        (new ReflectionProperty(AfterResponse::class, 'work'))->setValue($this->service(AfterResponse::class), []);
    }

    /**
     * The rows a process leaves when it dies: an answer, and the calls it had begun, by the id of each.
     *
     * @param list<array<string,mixed>> $content
     * @param array<string,ToolCallStatus> $calls
     */
    private function left(string $id, array $content, MessageStatus $status = MessageStatus::COMPLETE, array $calls = []): string
    {
        $em = $this->em();
        $answer = new ConversationMessageEntity($em->find(ConversationEntity::class, new Id($id)), 2, MessageRole::ASSISTANT, $content, $status);
        if ($status === MessageStatus::COMPLETE) {
            $answer->finish($content, $status, 'claude-sonnet-5-5', 10, 10, 'tool_use');
        }
        $em->persist($answer);
        foreach ($content as $block) {
            $state = $calls[$block['id'] ?? ''] ?? null;
            if ($state !== null) {
                $call = new ConversationToolCallEntity($answer, $block['id'], $block['name'], $block['input'], $state === ToolCallStatus::PENDING);
                if ($state === ToolCallStatus::DONE) {
                    $call->complete($block['input']);
                }
                $em->persist($call);
            }
        }
        $em->flush();
        $em->clear();
        $this->connection()->executeStatement("UPDATE conversation_work SET status = 'running', attempts = 1");

        return (string) $answer->getId();
    }

    /** @param array<string,mixed> $input */
    private static function use(string $id, string $name, array $input): array
    {
        return ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input];
    }

    /** The worker, with the clock put forward. False: nothing to take. */
    private function worker(): bool
    {
        $this->connection()->executeStatement('UPDATE conversation_work SET available_at = NOW() - INTERVAL 1 SECOND');
        $due = $this->service(ConversationWorks::class)->due();
        if ($due !== null) {
            $this->service(ConversationTurns::class)->work($due);
        }

        return $due !== null;
    }

    /** @param array<string,mixed> $body */
    private function press(string $id, string $button, array $body = []): void
    {
        self::assertSame(202, $this->request('POST', "$this->base/$id/$button", $this->a->creator, $body)->getStatusCode());
        $this->service(AfterResponse::class)->run();
    }

    /**
     * @param list<array<string,mixed>> $then
     * @return array{0:string,1:list<string>} The thread, and its two cards.
     */
    private function twoCards(array $then): array
    {
        $id = $this->thread();
        $this->answers([$this->answer([self::use('t1', 'start_recording', ['n' => 1]), self::use('t2', 'start_recording', ['n' => 2])], 'tool_use'), ...$then]);
        $this->say($id, 'Lance les deux films');
        $cards = array_values(array_filter($this->events($id), static fn(array $e): bool => $e['type'] === 'confirmation'));

        return [$id, array_map(static fn(array $e): string => $e['data']['tool_call_id'], $cards)];
    }

    /** @param array<string,mixed> $body */
    private function click(string $id, string $card, array $body): array
    {
        $response = $this->request('POST', "$this->base/$id/tool-calls/$card", $this->a->creator, $body);
        self::assertSame(202, $response->getStatusCode(), (string) $response->getBody());
        $this->service(AfterResponse::class)->run();

        return $this->json($response);
    }

    /** What the creator writes from their page while the agent works. */
    private function write(ConversationEntity $thread, string $text): void
    {
        $this->service(ConversationTurns::class)->ask($thread, $thread->getOwner(), $text);
    }

    /** A tool of the tests, and what happens while it runs. */
    private function during(string $name, Closure $do): ConversationTool
    {
        return new class ($name, $do) implements ConversationTool {
            public function __construct(private string $name, private Closure $do)
            {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function definition(): array
            {
                return ['name' => $this->name, 'description' => 'Outil de test', 'input_schema' => ['type' => 'object']];
            }

            public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
            {
                ($this->do)($conversation);

                return ['ok' => true];
            }
        };
    }

    /** Once, the first time this event is written. */
    private function when(string $type, Closure $do): void
    {
        $this->listen(new class ($this->em(), $type, $do) extends ConversationEvents {
            public function __construct(EntityManagerInterface $em, private string $type, private ?Closure $do)
            {
                parent::__construct($em);
            }

            public function append(ConversationEntity $conversation, string $type, array $data = []): int
            {
                $seq = parent::append($conversation, $type, $data);
                if ($type === $this->type && $this->do !== null) {
                    [$do, $this->do] = [$this->do, null];
                    $do($conversation);
                }

                return $seq;
            }
        });
    }

    private function listen(?ConversationEvents $events): void
    {
        (new ReflectionProperty(ConversationTurns::class, 'events'))->setValue($this->service(ConversationTurns::class), $events ?? $this->service(ConversationEvents::class));
    }

    /** What the agent does here is paid for. */
    protected function priced(Closure $do): void
    {
        $priced = $this->meter();
        $was = [];
        foreach ([ConversationTurns::class, ClaudeRelay::class] as $class) {
            $meter = new ReflectionProperty($class, 'meter');
            $was[] = [$meter, $this->service($class), $meter->getValue($this->service($class))];
            $meter->setValue($this->service($class), $priced);
        }
        try {
            $do();
        } finally {
            foreach ($was as [$meter, $service, $before]) {
                $meter->setValue($service, $before);
            }
        }
    }

    /** @return array<string,mixed> */
    protected function work(string $id): array
    {
        return $this->connection()->fetchAssociative('SELECT * FROM conversation_work WHERE conversation_id = UUID_TO_BIN(?) ORDER BY is_open DESC, created_at DESC, id DESC LIMIT 1', [$id]) ?: [];
    }

    /** How the last work said it ended. */
    private function ending(string $id): ?string
    {
        $events = $this->events($id);

        return end($events)['type'] === 'finish' ? end($events)['data']['status'] : null;
    }

    /** @return list<string> What the page shows, message by message. */
    private function words(string $id): array
    {
        return array_column($this->json($this->request('GET', "$this->base/$id", $this->a->creator))['messages'], 'text');
    }

    /** @return array<string,mixed> */
    private function state(): array
    {
        return json_decode((string) file_get_contents(self::$stateFile), true) ?: [];
    }

    /** @return list<array<string,mixed>> The bodies the provider was sent. */
    protected function streamed(): array
    {
        return array_map(static fn(array $r): array => json_decode($r['body'], true), parent::streamed());
    }

    /** What the model read as the result of a call. */
    private function given(string $toolUseId): string
    {
        foreach ($this->streamed() as $request) {
            foreach (array_merge(...array_column($request['messages'], 'content')) as $block) {
                if (($block['tool_use_id'] ?? '') === $toolUseId) {
                    return is_array($block['content']) ? $block['content'][0]['text'] : $block['content'];
                }
            }
        }
        self::fail("No result for {$toolUseId}");
    }

    /** @return list<string> */
    private function betas(): array
    {
        return array_column(parent::streamed(), 'beta');
    }
}
