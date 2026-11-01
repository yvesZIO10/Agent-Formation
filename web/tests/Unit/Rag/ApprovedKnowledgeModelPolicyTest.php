<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Ai\Domain\ValueObjects\Model;
use Dotenv\Dotenv;
use PHPUnit\Framework\TestCase;
use Rag\Application\Security\ApprovedKnowledgeModelPolicy;

final class ApprovedKnowledgeModelPolicyTest extends TestCase
{
    private array $environment = [];
    private array $processEnvironment = [];
    private const KEYS = ['ENVIRONMENT', 'INTERNAL_KNOWLEDGE_MODELS'];

    protected function setUp(): void
    {
        $this->environment = array_intersect_key($_ENV, array_flip(self::KEYS));
        foreach (self::KEYS as $key) {
            $this->processEnvironment[$key] = getenv($key);
            unset($_ENV[$key]);
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach (self::KEYS as $key) {
            unset($_ENV[$key]);
            $previous = $this->processEnvironment[$key];
            $previous === false ? putenv($key) : putenv($key . '=' . $previous);
        }
        $_ENV = $this->environment + $_ENV;
    }

    /** @dataProvider restrictedEnvironments */
    public function testAnEmptyAllowlistFailsClosedOutsideExplicitDevelopment(?string $environment): void
    {
        if ($environment !== null) {
            $_ENV['ENVIRONMENT'] = $environment;
        }
        $_ENV['INTERNAL_KNOWLEDGE_MODELS'] = ' , ';
        self::assertFalse((new ApprovedKnowledgeModelPolicy())->allows(new Model('unapproved-model')));
    }

    public static function restrictedEnvironments(): array
    {
        return [
            'installer production name' => ['prod'],
            'long production name' => ['production'],
            'normalized production name' => [' Production '],
            'missing environment' => [null],
            'unknown environment' => ['prd'],
            'staging requires approval too' => ['staging'],
        ];
    }

    public function testDotenvLoadedAllowlistIsUsedWithoutPutenvAndMatchesExactModelNames(): void
    {
        // Immutable dotenv populates $_ENV and does not call putenv().
        $_ENV = Dotenv::parse("ENVIRONMENT=prod\nINTERNAL_KNOWLEDGE_MODELS=' approved-model, second-model '\n") + $_ENV;
        self::assertFalse(getenv('INTERNAL_KNOWLEDGE_MODELS'));
        $policy = new ApprovedKnowledgeModelPolicy();

        self::assertTrue($policy->allows(new Model('approved-model')));
        self::assertTrue($policy->allows(new Model('second-model')));
        self::assertFalse($policy->allows(new Model('approved-model-extra')));
        self::assertFalse($policy->allows(new Model()));
    }

    public function testProcessConfigurationIsSupportedWhenDotenvHasNoValue(): void
    {
        putenv('ENVIRONMENT=prod');
        $policy = new ApprovedKnowledgeModelPolicy();
        self::assertFalse($policy->allows(new Model('unapproved-model')));
        putenv('INTERNAL_KNOWLEDGE_MODELS=approved-model');
        self::assertTrue($policy->allows(new Model('approved-model')));
        self::assertFalse($policy->allows(new Model('unapproved-model')));
    }

    public function testEmptyDotenvAllowlistCannotBeReplacedByAnOlderProcessAllowlist(): void
    {
        $_ENV['ENVIRONMENT'] = 'prod';
        $_ENV['INTERNAL_KNOWLEDGE_MODELS'] = '';
        putenv('INTERNAL_KNOWLEDGE_MODELS=unapproved-model');
        self::assertFalse((new ApprovedKnowledgeModelPolicy())->allows(new Model('unapproved-model')));
    }

    public function testExplicitLocalDevelopmentCanRunWithoutAnAllowlist(): void
    {
        $_ENV['ENVIRONMENT'] = 'test';
        self::assertTrue((new ApprovedKnowledgeModelPolicy())->allows(new Model('development-model')));
    }
}