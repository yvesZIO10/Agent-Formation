<?php

declare(strict_types=1);

use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Integration\MySql\MySqlTestCase;
use Tests\Support\RecordingTransport;

$root = dirname(__DIR__);

// The real application container, connected to the database described by the
// DB_* variables: the integration tests run on it.
$container = require $root . '/bootstrap/app.php';

if (!function_exists('__')) {
    function __(string $original, ...$args): string
    {
        // Same rules as Gettext\Formatter: an array of replacements, or sprintf arguments.
        return $args === [] ? $original : (is_array($args[0]) ? strtr($original, $args[0]) : sprintf($original, ...$args));
    }
}

if (!function_exists('p__')) {
    function p__(string $context, string $original, ...$args): string
    {
        return __($original, ...$args);
    }
}

if (!function_exists('n__')) {
    function n__(string $original, string $plural, int $value, ...$args): string
    {
        return __($value === 1 ? $original : $plural, ...$args);
    }
}

foreach (glob($root . '/tests/Support/*.php') ?: [] as $file) {
    require_once $file;
}

require_once __DIR__ . '/Integration/MySql/MySqlTestCase.php';
require_once __DIR__ . '/Integration/MySql/HttpTestCase.php';
require_once __DIR__ . '/Integration/MySql/PaystackTestCase.php';
require_once __DIR__ . '/Integration/MySql/AgentTestCase.php';
require_once __DIR__ . '/Integration/MySql/AssistantTestCase.php';
require_once __DIR__ . '/Integration/MySql/ConversationTestCase.php';
require_once __DIR__ . '/Integration/MySql/PlaysTheAgent.php';

// The default transport now counts as a failure: messages go to this one.
$container->set(TransportInterface::class, new RecordingTransport());

MySqlTestCase::useContainer($container);
