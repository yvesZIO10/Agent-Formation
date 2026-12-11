<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Infrastructure\SceneVisualGenerator;
use Assistant\Infrastructure\Embeddings;
use Billing\Infrastructure\MeteredMailer;
use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\Listeners\ChargeStorage;
use Doctrine\DBAL\ParameterType;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\StreamFactory;
use ReflectionClass;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mime\Email;
use Tests\Support\FakeGuardedClient;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Crédit unifié, PR 3b: images, embeddings, e-mails and storage paid by the company, at the lines of « Coûts et
 * crédits » (1000 credits a dollar, 20 % of margin here); no voice opens for a company with nothing left.
 */
final class CostCentersTest extends HttpTestCase
{
    private Company $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company('centres');
        $this->scope()->reset();
        $this->scope()->enter(
            $this->scope()->global(fn() => $this->em()->find(WorkspaceEntity::class, $this->c->workspace->getId())),
            $this->em()->find(UserEntity::class, $this->c->creator->getId()),
        );
    }

    public function testAnImageIsPaidAtWhatOpenRouterBilled(): void
    {
        $png = "\x89PNG\r\n\x1a\n" . str_repeat('x', 300);
        $http = new FakeGuardedClient([
            new JsonResponse(['data' => []]),
            new JsonResponse(['data' => [['b64_json' => base64_encode($png)]], 'usage' => ['cost' => 0.04]]),
        ]);
        (new SceneVisualGenerator($http, new RequestFactory(), new StreamFactory(), 'sk-or-test', meter: $this->meter()))->generate('Un cariste', model: 'google/test-image');

        self::assertSame([['media', -50.0]], $this->entries(), '0.04 $ at 20 %: 0.05 $, 50 credits');
    }

    /**
     * An image made is never free: when the provider says no price, the price of one image the founder set (0.04 $).
     * And an image a worker asks for a company (a drawing of a film) is written in the name of who asked for the film.
     */
    public function testAnImageWithNoPriceSaidIsPaidAtTheFlatPriceInTheNameOfWhoAsked(): void
    {
        $png = "PNG

" . str_repeat('x', 300);
        $http = new FakeGuardedClient([
            new JsonResponse(['data' => []]),
            new JsonResponse(['data' => [['b64_json' => base64_encode($png)]]]),
        ]);
        $workspace = $this->scope()->global(fn() => $this->em()->find(WorkspaceEntity::class, $this->c->workspace->getId()));
        $owner = $this->em()->find(UserEntity::class, $this->c->owner->getId());
        // As the film studio calls it: no person in the request, only the company of the film.
        $this->scope()->reset();
        $generator = new SceneVisualGenerator($http, new RequestFactory(), new StreamFactory(), 'sk-or-test', meter: $this->meter());
        $this->scope()->within($workspace, fn() => $generator->generate('Un cariste', model: 'google/test-image', by: $owner));

        self::assertSame([['media', -50.0]], $this->entries(), 'no price said: one image at 0.04 $ and 20 %, 50 credits');
        self::assertSame(
            $this->c->owner->getId()->getValue()->getBytes(),
            $this->connection()->fetchOne('SELECT user_id FROM credit_entry WHERE kind = ?', ['media']),
            'in the name of who asked',
        );
    }

    public function testTheTokensOfTheMeaningArePaid(): void
    {
        $vector = array_fill(0, Embeddings::DIMENSIONS, 0.1);
        $http = new FakeGuardedClient([new JsonResponse(['data' => [['index' => 0, 'embedding' => $vector]], 'usage' => ['prompt_tokens' => 1_000_000]])]);
        (new Embeddings($http, new RequestFactory(), new StreamFactory(), 'sk-test', meter: $this->meter()))->embed(['Bonjour']);

        self::assertSame([['files', -25.0]], $this->entries(), 'a million tokens at 0.02 $ and 20 %');
    }

    public function testAnEmailOfTheCompanyIsPaidPerRecipient(): void
    {
        $rates = new \Billing\Application\Services\CreditRates($this->em(), $this->service(\Ai\Application\AiModels::class), $this->service(\Ai\Infrastructure\OpenRouterCatalog::class), 1000, 20, 600);
        $rates->change('email:message', ['cost_usd' => 1.0], null);
        $meter = $this->meter();
        $mailer = new MeteredMailer(new Mailer(new NullTransport()), static fn() => $meter);

        $mailer->send((new Email())->from('a@platform.test')->to('b@centres.test', 'c@centres.test')->text('Rappel'));
        self::assertSame([['email', -2.5]], $this->entries(), 'two recipients, 1 $ the thousand e-mails at 20 %');

        $this->scope()->disable();
        $mailer->send((new Email())->from('a@platform.test')->to('b@centres.test')->text('Nouveau mot de passe'));
        self::assertCount(1, $this->entries(), 'the platform\'s own e-mails cost nobody');
    }

    public function testTheFilesKeptArePaidOnceADay(): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO workspace_usage (workspace_id, members, storage_bytes) VALUES (?, 1, 30000000000) ON DUPLICATE KEY UPDATE storage_bytes = 30000000000',
            [$this->c->workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        $charge = new ChargeStorage($this->connection(), $this->em(), $this->meter(), (new ReflectionClass($this->meter()))->getProperty('rates')->getValue($this->meter()));
        $event = (new ReflectionClass(CronEvent::class))->newInstanceWithoutConstructor();
        $charge($event);
        $charge($event);

        self::assertSame([['storage', -18.75]], $this->entries(), '30 GB for a day: 1 GB-month, 0.015 $ at 20 %, once');
    }

    public function testNoVoiceOpensWithNothingLeft(): void
    {
        $this->connection()->executeStatement(
            'UPDATE plan_snapshot SET creator_credits = 0 WHERE id = ?',
            [$this->c->subscription->getPlan()->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        $this->scope()->disable();
        $refused = $this->request('POST', "/api/workspaces/{$this->c->id()}/dictation/session", $this->c->creator, ['sdp' => "v=0\r\n"]);

        self::assertSame(402, $refused->getStatusCode(), (string) $refused->getBody());
        self::assertSame('credits_exhausted', $this->json($refused)['code']);
    }

    /** @return list<array{0:string,1:float}> */
    private function entries(): array
    {
        return array_map(static fn(array $r): array => [$r['kind'], round((float) $r['amount'], 6)], $this->connection()->fetchAllAssociative(
            'SELECT kind, amount FROM credit_entry WHERE workspace_id = ? ORDER BY created_at',
            [$this->c->workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        ));
    }
}
