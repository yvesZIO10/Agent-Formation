<?php
declare(strict_types=1);
namespace Tests\Unit\User;
use PHPUnit\Framework\TestCase;
use Shared\Domain\Exceptions\InvalidValueException;
use User\Application\Commands\CreateUserCommand;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
final class AccountNameTest extends TestCase
{
    public function testMicrosoftNumberedAccountCanCreateItsUserCommand(): void
    {
        $command = new CreateUserCommand('testeur1@example.test', 'Testeur1', 'Recette2');
        self::assertSame('Testeur1', $command->firstName->value);
        self::assertSame('Recette2', $command->lastName->value);
    }
    /** The apostrophe of a phone keyboard is not the straight one. */
    public function testBothApostrophesAreNames(): void
    {
        self::assertSame("N'Guessan", (new LastName("N'Guessan"))->value);
        self::assertSame('N’Guessan', (new LastName('N’Guessan'))->value);
        self::assertSame('M’Bengue', (new FirstName('M’Bengue'))->value);
    }
    /** @dataProvider invalidNames */
    public function testUnsafeOrOversizedNamesStillFail(string $class, string $value): void
    {
        $this->expectException(InvalidValueException::class);
        new $class($value);
    }
    public function invalidNames(): array
    {
        $cases=[];
        foreach([FirstName::class,LastName::class] as $class)
            foreach(['<script>','',str_repeat('A',51)] as $value) $cases[]=[$class,$value];
        return $cases;
    }
}
