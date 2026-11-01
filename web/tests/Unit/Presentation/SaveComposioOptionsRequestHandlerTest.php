<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\ServerRequest;
use Option\Application\Commands\DeleteOptionCommand;
use Option\Application\Commands\SaveOptionCommand;
use Option\Application\OptionSecretPolicy;
use Option\Application\OptionSubmissionSecretPreserver;
use Option\Infrastructure\OptionResolver;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Admin\Api\Options\SaveComposioOptionsRequestHandler;
use Shared\Infrastructure\CommandBus\Dispatcher;

/**
 * The body this handler receives is not made of arrays.
 *
 * RequestBodyParserMiddleware passes it through
 * `json_decode(json_encode(...))` without the associative flag, so every
 * nested level is a stdClass. The handler tested for `is_array` and returned
 * an empty 204 instead: the screen said « enregistré » and nothing was ever
 * written. This test submits the shape the middleware really produces.
 */
final class SaveComposioOptionsRequestHandlerTest extends TestCase
{
    /** @var list<object> */
    private array $dispatched = [];

    public function testASubmissionMadeOfObjectsIsSaved(): void
    {
        $handler = $this->handler();

        $handler->handle($this->request([
            'composio' => [
                'daily_limit' => '',
                'toolkits' => [
                    'gmail' => ['mode' => 'write', 'auth_config_id' => 'ac_x'],
                    'slack' => ['mode' => 'read', 'auth_config_id' => 'ac_y'],
                ],
            ],
        ]));

        $saves = array_values(array_filter(
            $this->dispatched,
            static fn (object $cmd): bool => $cmd instanceof SaveOptionCommand,
        ));

        self::assertCount(1, $saves, 'The submission has to reach the option store.');

        // Le meme piege qu'ailleurs : c'est un objet-valeur, pas une chaine.
        $written = json_decode((string) $saves[0]->value->value, true);

        self::assertSame(['gmail', 'slack'], array_keys($written['toolkits']));
        self::assertSame('write', $written['toolkits']['gmail']['mode']);
    }

    /** Removing a row only means something if the two maps are emptied first. */
    public function testTheReplacedMapsAreForgottenBeforeTheMerge(): void
    {
        $handler = $this->handler();

        $handler->handle($this->request([
            'composio' => ['toolkits' => ['gmail' => ['mode' => 'read']]],
        ]));

        $forgotten = [];
        foreach ($this->dispatched as $command) {
            if ($command instanceof DeleteOptionCommand) {
                $forgotten[] = $command->key->value;
            }
        }

        self::assertSame(['composio.toolkits', 'composio.actions'], $forgotten);
        self::assertInstanceOf(SaveOptionCommand::class, end($this->dispatched));
    }

    /** A body without the section is not a reason to touch anything. */
    public function testAnUnrelatedSubmissionWritesNothing(): void
    {
        $handler = $this->handler();

        $handler->handle($this->request(['smtp' => ['host' => 'localhost']]));

        self::assertSame([], $this->dispatched);
    }

    /** @param array<string,mixed> $body */
    private function request(array $body): ServerRequest
    {
        // Exactement ce que le middleware fabrique : des objets a tous les
        // niveaux, jamais des tableaux.
        return (new ServerRequest())->withParsedBody(
            json_decode((string) json_encode($body))
        );
    }

    private function handler(): SaveComposioOptionsRequestHandler
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            function (object $command): mixed {
                $this->dispatched[] = $command;

                return null;
            }
        );

        // Le preservateur de secrets a sa propre suite. Ici il travaille pour
        // de vrai, sur une base d'options vide, pour que ce test ne parle que
        // de la forme du corps recu.
        $resolver = $this->createMock(OptionResolver::class);
        $resolver->method('getOptionMap')->willReturn([]);

        return new SaveComposioOptionsRequestHandler(
            $dispatcher,
            new OptionSubmissionSecretPreserver($resolver, new OptionSecretPolicy()),
        );
    }
}
