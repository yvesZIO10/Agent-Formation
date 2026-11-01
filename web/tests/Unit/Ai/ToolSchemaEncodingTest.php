<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Every tool schema must encode to a JSON object, never to an array.
 *
 * `'properties' => []` reads as an empty object in PHP but `json_encode` emits
 * `[]`, and Anthropic rejects the whole request:
 *
 *     tools.15.custom.input_schema.properties: Input should be an object
 *
 * One parameterless tool poisons every call made with it exposed — not just its
 * own. That is what made the side discussion fail on Claude Haiku while the tool
 * itself was never even invoked.
 *
 * This walks the directory rather than a fixed list so a tool added later is
 * covered without anyone remembering to come back here.
 */
class ToolSchemaEncodingTest extends TestCase
{
    private const TOOLS_DIR = __DIR__ . '/../../../src/Ai/Infrastructure/Services/Tools';

    /**
     * @return array<string, array{string}>
     */
    public static function toolProvider(): array
    {
        $cases = [];

        foreach (glob(self::TOOLS_DIR . '/*.php') ?: [] as $file) {
            $name = basename($file, '.php');
            $class = 'Ai\\Infrastructure\\Services\\Tools\\' . $name;

            if (!class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);

            if ($reflection->isAbstract() || !$reflection->hasMethod('getDefinitions')) {
                continue;
            }

            $cases[$name] = [$class];
        }

        return $cases;
    }

    /**
     * @dataProvider toolProvider
     *
     * @param class-string $class
     */
    public function testSchemaPropertiesEncodeAsAnObject(string $class): void
    {
        $reflection = new ReflectionClass($class);

        // Instantiating means resolving each tool's dependencies. The schema is
        // a constant shape, so read it off an uninitialised instance instead.
        $definitions = $reflection
            ->newInstanceWithoutConstructor()
            ->getDefinitions();

        if (!array_key_exists('properties', $definitions)) {
            $this->addToAssertionCount(1);

            return;
        }

        $encoded = json_encode($definitions);

        $this->assertIsString($encoded);
        $this->assertStringNotContainsString(
            '"properties":[]',
            $encoded,
            $class . ' encodes an empty properties map as a JSON array. '
                . 'Anthropic rejects the entire request — use `new stdClass()`.'
        );

        $decoded = json_decode((string) $encoded);

        $this->assertIsObject(
            $decoded->properties,
            $class . ' must expose `properties` as a JSON object.'
        );
    }
}
