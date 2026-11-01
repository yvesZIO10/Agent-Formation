<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\ModelGate;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\Client;
use Ai\Infrastructure\Services\FalAi\KlingVoiceService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Voice\Domain\VoiceRepositoyInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/** g01, 28/09 : les garde-fous existants tiennent aussi par un appel direct. */
final class ModelGovernanceTest extends TestCase
{
    public function testADisabledOrUnpricedModelCannotGenerate(): void
    {
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => [
            ['key' => 'on', 'type' => 'image', 'enabled' => true, 'rates' => [['key' => 'on', 'unit' => 'image']]],
            ['key' => 'off', 'type' => 'image', 'enabled' => false, 'rates' => [['key' => 'off', 'unit' => 'image']]],
            ['key' => 'free', 'type' => 'image', 'enabled' => true, 'rates' => [['key' => 'free', 'unit' => 'image']]],
        ]]]);
        $gate = new ModelGate($registry, new CostCalculator($registry, ['on' => 10, 'off' => 10]));

        $gate->assertUsable(new Model('on'));
        // A key the registry does not know (a voice's own model) keeps its own checks.
        $gate->assertUsable(new Model('eleven_multilingual_v2'));

        foreach (['off' => 'désactivé', 'free' => 'pas encore de tarif'] as $key => $says) {
            try { $gate->assertUsable(new Model($key)); self::fail("$key must be refused"); }
            catch (ModelNotAccessibleException $error) { self::assertStringContainsString($says, $error->getMessage()); }
        }
    }

    public function testTheModelsThatWorkOnARealFaceAreKnown(): void
    {
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => [
            ['key' => 'lipsync', 'config' => ['product' => ['workflows' => ['video.lipsync']]]],
            ['key' => 'packshot', 'config' => ['product' => ['workflows' => ['image.product-shot']]]],
        ]]]);
        $gate = new ModelGate($registry, new CostCalculator($registry, []));

        self::assertTrue($gate->takesAFace(new Model('lipsync')));
        self::assertFalse($gate->takesAFace(new Model('packshot')));
        self::assertFalse($gate->takesAFace(new Model('unknown')));
    }

    public function testNoVoiceIsClonedWithoutTheSwitchAndTheConsent(): void
    {
        $voices = fn (bool $enabled) => new KlingVoiceService($this->createMock(Client::class), $this->createMock(CdnInterface::class),
            $this->createMock(EntityManagerInterface::class), $this->createMock(Dispatcher::class), $this->createMock(VoiceRepositoyInterface::class),
            cloningEnabled: $enabled);
        $file = $this->createMock(UploadedFileInterface::class);
        $file->expects(self::never())->method('getStream');
        $clone = fn (KlingVoiceService $service, bool $consented) => $service->prepareFromUploadedAudio(
            $this->createMock(WorkspaceEntity::class), $this->createMock(UserEntity::class), $file, KlingVoiceService::SOURCE_UPLOAD, null, $consented);

        foreach ([[false, true, 'désactivé'], [true, false, 'accord écrit']] as [$enabled, $consented, $says]) {
            try { $clone($voices($enabled), $consented); self::fail('refused before reading the sample'); }
            catch (DomainException $error) { self::assertStringContainsString($says, $error->getMessage()); }
        }
    }
}
