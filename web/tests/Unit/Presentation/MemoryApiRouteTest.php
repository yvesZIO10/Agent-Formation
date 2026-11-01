<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

/**
 * `/library/memories` peut matcher deux motifs : le litteral, et le
 * `/library/[...:type]?` de LibraryApi dont POST appartient deja au
 * televersement d'images. Ce test fige le fait que les endpoints des souvenirs
 * ne vivent PAS sous LibraryApi.
 *
 * Cela ne suffit pas : `memories` figure aussi dans la liste des types de
 * LibraryApi, donc les deux motifs matchent bel et bien, et le routeur depart
 * les ex aequo par l'ordre de parcours du disque — non trie, donc dependant du
 * systeme de fichiers. Le POST des souvenirs porte donc une priorite haute, la
 * seule chose qui rende la resolution deterministe.
 */
final class MemoryApiRouteTest extends TestCase
{
    private const DIR = 'src/Presentation/RequestHandlers/Api/Library/Memories';

    public function testMemoryEndpointsDeclareTheirOwnLiteralPrefix(): void
    {
        $base = $this->read('MemoriesApi.php');

        self::assertStringContainsString(
            "#[Path('/library/memories')]",
            $base,
            'Le prefixe doit etre litteral, sans segment de type.'
        );
        self::assertStringContainsString(
            'extends Api',
            $base,
            'MemoriesApi ne doit pas heriter de LibraryApi, dont le chemin porte le type.'
        );
    }

    /**
     * Sans elle, l'appel tombait sur le televersement d'images sous Linux et
     * repondait « Uploads are only supported for image and video library
     * items » — la creation d'un souvenir etait impossible en production.
     */
    public function testMemoryCreationOutranksTheLibraryUploadRoute(): void
    {
        self::assertMatchesRegularExpression(
            '/#\[Route\(\s*path: \'\/\',\s*method: RequestMethod::POST,'
                . '\s*priority: Priority::HIGH\s*\)\]/',
            $this->read('CreateMemoryRequestHandler.php'),
            'Le POST des souvenirs doit primer sur `POST /` de LibraryApi, que '
                . 'l\'ordre de parcours du disque place avant ou apres lui.'
        );
    }

    public function testMemoryHandlersExtendTheDedicatedBase(): void
    {
        foreach (['CreateMemoryRequestHandler.php', 'ReadMemoryQuotaRequestHandler.php'] as $file) {
            self::assertStringContainsString(
                'extends MemoriesApi',
                $this->read($file),
                $file . ' doit hériter de MemoriesApi.'
            );
        }
    }

    public function testCreationIsGuardedAgainstDemoEnvironments(): void
    {
        self::assertStringContainsString(
            'DemoEnvironmentMiddleware',
            $this->read('CreateMemoryRequestHandler.php'),
            'Comme toute ecriture de la bibliotheque.'
        );
    }

    /**
     * Le quota est expose en lecture seule : personne ne doit pouvoir le
     * relever depuis le client.
     */
    public function testQuotaEndpointIsReadOnly(): void
    {
        $source = $this->read('ReadMemoryQuotaRequestHandler.php');

        self::assertStringContainsString('RequestMethod::GET', $source);
        self::assertStringNotContainsString('RequestMethod::POST', $source);
        self::assertStringNotContainsString('RequestMethod::PATCH', $source);
    }

    private function read(string $file): string
    {
        $path = dirname(__DIR__, 3) . '/' . self::DIR . '/' . $file;

        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
