<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use Shared\Domain\ProviderNames;

/** A supplier of the platform is never named to a customer; the company's own apps still are (07/12). */
final class ProviderNamesTest extends TestCase
{
    public function testASupplierIsHiddenAndTheCompanysAppsAreNot(): void
    {
        foreach (['OpenAI est injoignable.', 'Google a répondu 403.', 'La clé Anthropic manque.', 'ElevenLabs injoignable.', 'Échec chez Composio.'] as $message) {
            self::assertSame(ProviderNames::NEUTRAL, ProviderNames::hide($message), $message);
        }
        foreach (["L'application « googledrive » n'est pas branchée.", 'Le fichier Google Drive est introuvable.', 'Ajoutez un événement dans Google Agenda.', 'Le scénario est prêt.'] as $message) {
            self::assertSame($message, ProviderNames::hide($message), $message);
        }
    }
}
