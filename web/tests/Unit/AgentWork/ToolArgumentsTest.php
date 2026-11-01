<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Application\ToolArguments;
use AgentWork\Domain\MissionException;
use PHPUnit\Framework\TestCase;
final class ToolArgumentsTest extends TestCase
{
    /** @dataProvider invalidArguments */
    public function testRejectsInvalidNestedArguments(mixed $value, array $schema): void
    {
        $this->expectException(MissionException::class); ToolArguments::validate($value, $schema);
    }
    public static function invalidArguments(): iterable
    {
        yield [['n' => '2'], ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']]]];
        yield [['items' => [1, 'two']], ['type' => 'object', 'properties' => ['items' => ['type' => 'array', 'items' => ['type' => 'integer']]]]];
        yield [['target' => ['unexpected' => true]], ['type' => 'object', 'properties' => ['target' => ['type' => 'object', 'additionalProperties' => false]]]];
        yield [[], ['type' => 'object', 'required' => ['name']]];
        yield [-1, ['type' => 'number', 'minimum' => 0]];
        yield ['long', ['type' => 'string', 'maxLength' => 3]];
        yield ['delete', ['type' => 'string', 'enum' => ['read']]];
    }
    public function testAllowsNullableStructuredValue(): void
    {
        ToolArguments::validate(['note' => null, 'ids' => [1, 2]], ['type' => 'object', 'properties' => [
            'note' => ['type' => ['string', 'null']], 'ids' => ['type' => 'array', 'items' => ['type' => 'integer']]]]);
        self::assertTrue(true);
    }
}
