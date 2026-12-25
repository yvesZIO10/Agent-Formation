<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\FilmJobs;
use Agent\Application\MediaPlayback;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Closure;
use Conversation\Application\AgentAlerts;
use Conversation\Application\ConversationContext;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\ConversationTurns;
use Conversation\Application\ToolRefusal;
use Conversation\Application\Tools\CreateTrainingRequestTool;
use Conversation\Application\Tools\GetJobStatusTool;
use Conversation\Application\Tools\MakeFilmTool;
use Conversation\Application\Tools\OpenConversationTool;
use Conversation\Application\Tools\Studio2dProjects;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\ValueObjects\ToolCallStatus;
use Conversation\Infrastructure\AfterResponse;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * A thread carries one production at a time. For several, the agent opens a conversation for each of the others, and it
 * is told once what came of them, where the creator asked, when they are all over.
 */
final class AgentProductionsTest extends ConversationTestCase
{
    use PlaysTheAgent;

    private const ASKED = 'Fais deux films : la sécurité, puis l’accueil des visiteurs. Pas de musique dans le second.';
    private const SAFETY = ['title' => 'Les gestes qui sauvent', 'brief' => 'Un film de 45 secondes sur la sécurité.'];
    private const WELCOME = ['title' => 'Bienvenue', 'brief' => 'Un film de 30 secondes sur l’accueil, sans musique.'];
    private const PART = ['title' => 'Film : accueil [visiteurs]', 'request' => 'Un film de 30 secondes sur l’accueil des visiteurs.', 'files' => ['charte.txt']];

    public function testEachFilmHasItsConversation(): void
    {
        [$home, $other] = $this->twoFilms();

        self::assertSame(['Les gestes qui sauvent', 'Bienvenue'], array_map(fn(string $id): ?string => $this->conversation($id)->getTrainingRequest()?->getTitle(), [$home, $other]));
        // Its creator sees there what is made, and with what.
        $seen = $this->json($this->request('GET', "$this->base/$other", $this->a->creator));
        self::assertStringContainsString("depuis « Fais deux films", $seen['messages'][0]['text']);
        self::assertStringContainsString('Un film de 30 secondes sur l’accueil des visiteurs.', $seen['messages'][0]['text']);
        self::assertSame(['charte.txt'], array_column($seen['messages'][0]['generated_files'], 'filename'));
        self::assertStringNotContainsString('dans le second', $seen['messages'][0]['text'], 'their own words are for the agent');
        // The agent reads the words of the creator as they wrote them, and the file.
        $read = json_encode($this->streamed()[2]['messages'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ([self::ASKED, $home, 'Nos visiteurs portent un badge bleu.', 'Un film de 30 secondes sur l’accueil des visiteurs.'] as $told) {
            self::assertStringContainsString($told, $read);
        }
        // The card under the answer leads there.
        $card = array_column(array_filter($this->events($home), static fn(array $e): bool => $e['type'] === 'tool-result' && $e['data']['name'] === 'open_conversation'), 'data')[0];
        self::assertSame(["/app/chat/$other", self::PART['title']], [$card['result']['route'], $card['result']['label']]);
    }

    public function testWhatCameOfThemIsToldOnceWhereTheyWereAskedFor(): void
    {
        [$home, $other] = $this->twoFilms();
        $before = $this->words($home);

        $this->sweep();
        self::assertSame($before, $this->words($home), 'its film is not made yet');
        self::assertSame(["/app/chat/$home"], $this->bell(), 'nor is it over where it was opened');

        $this->filmOf($other, 'ready');
        $this->answers([$this->text('Le film sur l’accueil est prêt.')]);
        $this->sweep();
        self::assertSame("La conversation ouverte d'ici a fini : « [Film : accueil (visiteurs)](/app/chat/$other) ».", $this->words($home)[count($before)]);
        self::assertTrue($this->worker());

        self::assertSame('Le film sur l’accueil est prêt.', array_last($this->words($home)));
        $read = json_encode(array_last($this->streamed())['messages'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString('\"production\":\"vidéo prête\",\"last_words\":\"Le scénario arrive.\"', $read);
        $after = $this->words($home);
        $this->sweep();
        self::assertFalse($this->worker());
        self::assertSame($after, $this->words($home), 'once');
        self::assertSame(["/app/chat/$home", "/app/chat/$home"], $this->bell());
    }

    /** @dataProvider ends */
    public function testWhatBecameOfAProduction(string $status, ?string $reason, bool $over, string $state): void
    {
        [$home] = $this->twoFilms();
        $this->filmOf($home, $status, $reason);

        self::assertSame($over ? $state : null, $this->service(MediaPlayback::class)->outcome($this->conversation($home)->getTrainingRequest()));
        // The agent is told the same everywhere, and never the status of a request that no workstation makes.
        $told = $this->service(GetJobStatusTool::class)->call($this->conversation($home), $this->creator(), []);
        self::assertSame($state, $told['state']);
        self::assertArrayNotHasKey('status', $told);
        $context = array_column($this->service(ConversationContext::class)->news($this->conversation($this->thread()), $this->creator(), []), 'text', 'name');
        self::assertStringContainsString("production « Les gestes qui sauvent », $state.", $context['travaux']);
    }

    /** @return array<string,array{0:string,1:?string,2:bool,3:string}> */
    public static function ends(): array
    {
        return [
            'asked' => ['uploading', null, false, 'scénario demandé à l\'atelier, pas encore écrit : rien n\'est à relire'],
            'ready' => ['ready', null, true, 'vidéo prête'],
            'given up' => ['failed', FilmJobs::CANCELLED, true, 'annulée par le créateur, d\'un clic dans le canevas'],
            'failed' => ['failed', 'La voix manque.', true, 'en échec : La voix manque.'],
        ];
    }

    public function testAProductionInProgressIsNeverReplaced(): void
    {
        [$home] = $this->twoFilms();
        $film = $this->service(MakeFilmTool::class);
        $again = fn() => $film->call($this->conversation($home), $this->creator(), self::WELCOME);

        $this->refused($again);
        $this->refused(fn() => $this->service(CreateTrainingRequestTool::class)->call($this->conversation($home), $this->creator(), ['prompt' => 'Créer un client', 'software' => 'web']));
        $this->filmOf($home, 'ready');
        self::assertTrue($again()['planning'], 'over: another one may take its place');

        // A tutorial being filmed keeps its thread too: the pictures of a film took it away.
        $thread = $this->conversation($this->thread());
        $tutorial = new TrainingRequestEntity($thread->getWorkspace(), $this->creator(), 'Créer un client', TrainingSoftware::WEB);
        $this->em()->persist($tutorial);
        $thread->attach($tutorial);
        $this->em()->flush();
        $project = fn(): array => Studio2dProjects::ensure($this->em(), $this->service(MediaPlayback::class), $thread->getWorkspace(), $this->creator(), $thread, 'Un film');
        $this->refused($project);
        self::assertSame($tutorial, $thread->getTrainingRequest());
        $tutorial->markServerRendered();
        self::assertNotSame($tutorial, $project()['request']);
    }

    public function testAConversationIsOpenedWithinLimits(): void
    {
        $home = $this->thread();
        $tool = $this->service(OpenConversationTool::class);
        $part = ['title' => 'Un film', 'request' => 'Un film sur l’accueil.'];
        $open = fn(array $input = [], ?string $from = null, ?UserEntity $by = null): array => $tool->call($this->conversation($from ?? $home), $by ?? $this->creator(), $input + $part);
        $fails = static function (string $why, Closure $do): void {
            try {
                $do();
                self::fail($why);
            } catch (RuntimeException $e) {
                self::assertStringContainsString($why, $e->getMessage());
            }
        };

        $fails('Seul le créateur', fn() => $open(by: $this->em()->find(UserEntity::class, $this->a->owner->getId())));
        $fails('titre', fn() => $open(['title' => '  ']));
        $fails('pas de fichier « absent.txt »', fn() => $open(['files' => ['absent.txt']]));
        self::assertSame(0, $this->opened());

        $first = $open()['conversation_id'];
        $fails('elle-même une part', fn() => $open(from: $first));
        for ($i = 1; $i < OpenConversationTool::MOST; $i++) {
            $open();
        }
        $fails('5 conversations', $open);
        self::assertSame(5, $this->opened());
        self::assertNotContains('open_conversation', $this->service(ConversationToolbox::class)->ofHelpers());

        // Each has its own budget: once over they make room for others, up to a number for one request of the creator.
        $other = $this->asked('Fais tous les films du mois');
        $uses = array_map(static fn(int $n): array => self::use("o$n", 'open_conversation', $part), range(1, OpenConversationTool::MOST_IN_ALL));
        $this->left($other, $uses, calls: array_fill_keys(array_column($uses, 'id'), ToolCallStatus::DONE));
        $fails('10 conversations', fn() => $open(from: $other));
        $this->write($this->conversation($other), 'Continue');
        self::assertArrayHasKey('conversation_id', $open(from: $other));
    }

    public function testAFileOfTwoConversationsLastsAsLongAsOneOfThem(): void
    {
        [$home, $other] = $this->twoFilms();
        $shared = $this->connection()->fetchAllKeyValue("SELECT BIN_TO_UUID(conversation_id), BIN_TO_UUID(id) FROM conversation_attachment WHERE name = 'charte.txt'");
        self::assertCount(2, $shared);
        $bytes = fn(string $id): array => [($r = $this->request('GET', "$this->base/$id/files/{$shared[$id]}", $this->a->creator))->getStatusCode(), (string) $r->getBody()];
        $files = fn(): int => (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM file');
        $kept = $files();
        $delete = function (string $id): void {
            self::assertSame(204, $this->request('DELETE', "$this->base/$id", $this->a->creator)->getStatusCode());
            $this->service(AfterResponse::class)->run();
        };

        $delete($home);
        self::assertSame([200, 'Nos visiteurs portent un badge bleu.'], $bytes($other));
        self::assertSame($kept, $files());

        $delete($other);
        self::assertSame($kept - 1, $files());
    }

    /** @return array{0:string,1:string} The thread where two films were asked for, and the one opened for the second. */
    private function twoFilms(): array
    {
        $home = $this->thread();
        $this->answers([
            $this->answer([self::use('t1', 'make_film', self::SAFETY), self::use('t2', 'open_conversation', self::PART)], 'tool_use'),
            $this->text('Le premier se prépare ici, le second dans sa conversation.'),
            $this->toolUse('t3', 'make_film', self::WELCOME),
            $this->text('Le scénario arrive.'),
        ]);
        $this->say($home, self::ASKED, [$this->drop($home, 'charte.txt', 'Nos visiteurs portent un badge bleu.')]);
        self::assertTrue($this->worker(), 'the other one is at work too');
        $other = array_column($this->json($this->request('GET', $this->base, $this->a->creator))['data'], 'id', 'title')[self::PART['title']] ?? null;
        self::assertIsString($other);
        self::assertSame(['done', 'done'], [$this->work($home)['status'], $this->work($other)['status']]);

        return [$home, $other];
    }

    private function filmOf(string $id, string $status, ?string $reason = null): void
    {
        $this->connection()->executeStatement(
            'UPDATE media_asset m JOIN conversation c ON c.training_request_id = m.training_request_id SET m.status = ?, m.failure_reason = ? WHERE c.id = UUID_TO_BIN(?)',
            [$status, $reason, $id],
        );
        $this->em()->clear();
    }

    private function refused(Closure $do): void
    {
        try {
            $do();
            self::fail('A production is in progress');
        } catch (ToolRefusal $e) {
            self::assertSame('Ce fil a déjà une production en cours.', $e->shown);
            self::assertStringContainsString('open_conversation', $e->getMessage());
        }
    }

    private function sweep(): void
    {
        $this->service(ConversationTurns::class)->sweepOpened();
        $this->em()->clear();
    }

    /** @return list<string> Where the bell leads, once their page was closed for more than a minute. */
    private function bell(): array
    {
        $this->connection()->executeStatement('UPDATE conversation_work SET notify_at = NOW() WHERE notify_at IS NOT NULL');
        $this->service(AgentAlerts::class)->sweep();

        return array_column($this->json($this->request('GET', "/api/workspaces/{$this->a->id()}/notifications", $this->a->creator))['data'], 'href');
    }

    private function opened(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM conversation WHERE opened_from_id IS NOT NULL');
    }

    private function conversation(string $id): ConversationEntity
    {
        return $this->em()->find(ConversationEntity::class, new Id($id));
    }

    private function creator(): UserEntity
    {
        return $this->em()->find(UserEntity::class, $this->a->creator->getId());
    }
}
