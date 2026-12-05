<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\PolicyViewRequestHandler;
use Presentation\Response\ViewResponse;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

/** The legal notice opens on the business of Settings › Public details; the other policies are shown as written. */
final class PolicyViewRequestHandlerTest extends TestCase
{
    public function testTheLegalNoticeStartsWithTheNameAndAddressOfTheBusiness(): void
    {
        $content = $this->content('legal', [
            'option.policies.legal' => '## Hébergement',
            'option.business.name' => 'DemoBox SARL',
            'option.business.address' => "Rue 10\nDakar",
        ]);

        self::assertSame("**DemoBox SARL**  \nRue 10  \nDakar\n\n## Hébergement", $content);
    }

    public function testWithoutABusinessTheLegalNoticeIsShownAsWritten(): void
    {
        self::assertSame('## Hébergement', $this->content('legal', ['option.policies.legal' => '## Hébergement']));
    }

    public function testTheOtherPoliciesGetNoBusinessHeader(): void
    {
        self::assertSame('Données', $this->content('dpa', ['option.policies.dpa' => 'Données', 'option.business.name' => 'DemoBox SARL']));
    }

    /** @param array<string, string> $options */
    private function content(string $policy, array $options): string
    {
        $container = new class ($options) implements ContainerInterface {
            /** @param array<string, string> $options */
            public function __construct(private array $options)
            {
            }

            public function get(string $id): mixed
            {
                if (!$this->has($id)) {
                    throw new class ("$id") extends \RuntimeException implements NotFoundExceptionInterface {
                    };
                }

                return $this->options[$id];
            }

            public function has(string $id): bool
            {
                return array_key_exists($id, $this->options);
            }
        };

        $response = (new PolicyViewRequestHandler($container))
            ->handle((new ServerRequest(method: 'GET', uri: '/policies/' . $policy))->withAttribute('policy', $policy));

        self::assertInstanceOf(ViewResponse::class, $response);

        return $response->getData()['policy_page']['content'];
    }
}
