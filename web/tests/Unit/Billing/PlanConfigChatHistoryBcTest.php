<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Ai\Infrastructure\Services\Tools\CapabilityRegistry;
use Billing\Domain\ValueObjects\PlanConfig;
use PHPUnit\Framework\TestCase;

/**
 * Separer l'historique de la memoire touche l'hydratation de la configuration
 * de facturation. Ce test est le filet : un forfait enregistre avant la
 * separation ne doit rien perdre au deploiement.
 */
final class PlanConfigChatHistoryBcTest extends TestCase
{
    public function testAPlanSavedBeforeTheSplitKeepsItsChatHistory(): void
    {
        $config = new PlanConfig(['tools' => ['memory' => true]]);

        self::assertTrue(
            $config->tools['chat_history'],
            'Refuser l\'historique supprimerait une fonctionnalite deja utilisee.'
        );
    }

    public function testAPlanWithoutMemoryDoesNotGainChatHistory(): void
    {
        $config = new PlanConfig(['tools' => ['memory' => false]]);

        self::assertFalse($config->tools['chat_history']);
    }

    /**
     * Une fois la cle enregistree, la volonte de l'exploitant l'emporte : c'est
     * la distinction « jamais enregistre » / « enregistre a false ».
     */
    public function testAnExplicitChoiceWins(): void
    {
        $off = new PlanConfig([
            'tools' => ['memory' => true, 'chat_history' => false],
        ]);
        $on = new PlanConfig([
            'tools' => ['memory' => false, 'chat_history' => true],
        ]);

        self::assertFalse($off->tools['chat_history']);
        self::assertTrue($on->tools['chat_history']);
    }

    public function testTheTwoRightsRoundTripThroughSerialization(): void
    {
        $original = new PlanConfig([
            'tools' => ['memory' => true, 'chat_history' => false],
        ]);

        $reloaded = new PlanConfig(
            json_decode((string) json_encode($original), true)
        );

        self::assertTrue($reloaded->tools['memory']);
        self::assertFalse($reloaded->tools['chat_history']);
    }

    /**
     * Meme raisonnement pour l'interrupteur d'exploitation : tant que celui de
     * l'historique n'a jamais ete enregistre, il herite de celui de la memoire.
     */
    public function testTheGlobalSwitchIsInheritedUntilItIsSavedOnce(): void
    {
        $registry = new CapabilityRegistry();

        $inherited = $registry->allForPlan(
            new PlanConfig(['tools' => ['memory' => true]]),
            ['memory' => ['is_enabled' => true]]
        );

        self::assertTrue($this->capability($inherited, 'chat_history')['is_feature_enabled']);

        $explicitlyOff = $registry->allForPlan(
            new PlanConfig(['tools' => ['memory' => true]]),
            [
                'memory' => ['is_enabled' => true],
                'chat_history' => ['is_enabled' => false],
            ]
        );

        self::assertFalse($this->capability($explicitlyOff, 'chat_history')['is_feature_enabled']);
    }

    /**
     * @param array<int,array<string,mixed>> $capabilities
     * @return array<string,mixed>
     */
    private function capability(array $capabilities, string $key): array
    {
        foreach ($capabilities as $capability) {
            if ($capability['key'] === $key) {
                return $capability;
            }
        }

        self::fail(sprintf('Capacite « %s » absente du registre.', $key));
    }
}
