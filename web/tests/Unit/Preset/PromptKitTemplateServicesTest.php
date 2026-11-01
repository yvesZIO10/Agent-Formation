<?php

declare(strict_types=1);

namespace Tests\Unit\Preset;

use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\ArtifactFormat;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\PresetPart;
use Billing\Domain\ValueObjects\CreditCount;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\Title;
use Billing\Domain\ValueObjects\PlanConfig;
use PHPUnit\Framework\TestCase;
use Preset\Application\CommandHandlers\CreatePresetCommandHandler;
use Preset\Application\Commands\CreatePresetCommand;
use Preset\Application\Services\OutputTemplateDataBuilder;
use Presentation\Resources\Api\PromptKitTemplateResource;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Placeholder\ParserService;
use Preset\Domain\Placeholder\PlaceholderFactory;
use Preset\Domain\Repositories\PresetRepositoryInterface;
use Preset\Domain\ValueObjects\Scope;
use Preset\Domain\ValueObjects\Template;
use Preset\Domain\ValueObjects\Title as PresetTitle;
use Preset\Domain\ValueObjects\Type;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\Markdown\SafeMarkdownRenderer;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;

final class PromptKitTemplateServicesTest extends TestCase
{
    public function testTablePlaceholderRendersMarkdownRows(): void
    {
        $parser = new ParserService(new PlaceholderFactory());
        $template = 'Items: { line_items | type:table | columns:description=Description;quantity=Qty }';

        $rendered = $parser->fillTemplate($template, [
            'line_items' => [
                [
                    'description' => 'Audit | strategy',
                    'quantity' => 2,
                ],
                [
                    'description' => '',
                    'quantity' => '',
                ],
            ],
        ]);

        self::assertStringContainsString('| Description | Qty |', $rendered);
        self::assertStringContainsString('| Audit \| strategy | 2 |', $rendered);
        self::assertStringNotContainsString('line_items', $rendered);
    }

    public function testTableRowsTypedAsTextReachThePrompt(): void
    {
        $parser = new ParserService(new PlaceholderFactory());

        $rendered = $parser->fillTemplate(
            'Items: { line_items | type:table | columns:description=Description;quantity=Qty }',
            ['line_items' => "Audit, 2
Atelier, 1"]
        );

        self::assertSame("Items: Audit, 2
Atelier, 1", $rendered);
    }

    public function testBothAccoladeStylesAreShownAndFilledAlike(): void
    {
        $parser = new ParserService(new PlaceholderFactory());
        $template = 'Bonjour {{ client }}, voici { deliverable | label:Livrable }.';

        $preset = new PresetEntity(Type::COMPLETION, new PresetTitle('Message client'));
        $preset->setTemplate(new Template($template));

        $fields = ((new PromptKitTemplateResource($preset))->jsonSerialize())['input_fields'];

        // What the form offers is what the generation looks up.
        self::assertSame(
            ['client', 'deliverable'],
            array_column($fields, 'name')
        );
        self::assertSame(
            ['client', 'deliverable'],
            array_map(
                static fn($placeholder): string => $placeholder->name,
                $parser->parse($template)
            )
        );

        self::assertSame(
            'Bonjour Acme, voici la refonte.',
            $parser->fillTemplate($template, [
                'client' => 'Acme',
                'deliverable' => 'la refonte',
            ])
        );
    }

    public function testOutputTemplateDataBuilderSplitsScalarsAndCollections(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = new DocumentEntity(
            $workspace,
            $user,
            new Model('test-document-model'),
            new Title('Export title'),
            null,
            RequestParams::fromArray([
                'client_name' => 'Acme',
                'approved' => true,
                'line_items' => [
                    [
                        'description' => 'Discovery',
                        'amount' => 1200,
                    ],
                ],
            ])
        );
        $document->setContent(new Content("# Heading

<script>alert(1)</script>"));

        $builder = new OutputTemplateDataBuilder(new SafeMarkdownRenderer());
        $data = $builder->build($document);

        self::assertSame('Acme', $data['scalars']['client_name']);
        self::assertSame('1', $data['scalars']['approved']);
        self::assertSame('Export title', $data['scalars']['document_title']);
        self::assertStringContainsString('<h1>Heading</h1>', $data['scalars']['document_html']);

        // What the model wrote is not markup we hand to whoever opens the
        // exported file.
        self::assertStringNotContainsString('<script>', $data['scalars']['document_html']);
        self::assertSame('Discovery', $data['collections']['line_items'][0]['description']);
        self::assertArrayNotHasKey('line_items', $data['scalars']);

        // The edit screen marks an output template's fields as covered against
        // this list, so it may not drift from what build() actually produces.
        self::assertSame(
            OutputTemplateDataBuilder::SYSTEM_FIELDS,
            array_values(array_diff(
                array_keys($data['scalars']),
                ['client_name', 'approved']
            ))
        );
    }

    public function testCanvasDocumentTakesItsFieldsFromThePresetAnswers(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $model = new Model('test-chat-model');

        $conversation = new ConversationEntity($workspace, $user);
        MessageEntity::userMessage(
            $conversation,
            new PartCollection([
                new PresetPart('secret prompt', [
                    ['name' => 'client_name', 'label' => 'Client', 'value' => 'Acme'],
                ]),
            ]),
            $user,
            $model,
            new CreditCount(0)
        );

        $artifact = new ArtifactEntity(
            $workspace,
            $user,
            $model,
            'proposal',
            new Title('Proposal'),
            ArtifactFormat::MARKDOWN,
            new Content('# Proposal'),
            conversation: $conversation,
        );

        $data = (new OutputTemplateDataBuilder(new SafeMarkdownRenderer()))->build($artifact);

        self::assertSame('Acme', $data['scalars']['client_name']);
        self::assertSame('Proposal', $data['scalars']['document_title']);
        self::assertStringContainsString('<h1>Proposal</h1>', $data['scalars']['document_html']);

        // Shared without its chat: the answers stay in the chat.
        $shared = (new OutputTemplateDataBuilder(new SafeMarkdownRenderer()))->build($artifact, false);
        self::assertArrayNotHasKey('client_name', $shared['scalars']);
        self::assertSame('Proposal', $shared['scalars']['document_title']);
    }

    public function testWriterPlanConfigKeepsPromptKitLimits(): void
    {
        $config = new PlanConfig([
            'writer' => [
                'is_enabled' => true,
                'model' => 'gpt-4.1-mini',
                'custom_templates_limit' => '5',
                'workspace_templates_enabled' => true,
            ],
        ]);

        self::assertTrue($config->writer->isEnabled);
        self::assertSame(5, $config->writer->customTemplatesLimit);
        self::assertTrue($config->writer->workspaceTemplatesEnabled);

        $serialized = $config->toArray();
        self::assertSame(5, $serialized['writer']['custom_templates_limit']);
        self::assertTrue($serialized['writer']['workspace_templates_enabled']);
    }

    public function testPersonalPromptKitTemplateMayReuseExistingPromptText(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $repo = $this->createMock(PresetRepositoryInterface::class);
        $repo->method('sort')->willReturnSelf();
        $repo->method('setMaxResults')->willReturnSelf();
        $repo->method('getIterator')->willReturn(new \ArrayIterator());
        $repo->expects(self::never())->method('ofTemplate');
        $repo->expects(self::once())->method('add')->willReturnSelf();

        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::once())->method('dispatch');
        $bus = $this->createMock(Dispatcher::class);

        $command = (new CreatePresetCommand('completion', 'Reusable prompt'))
            ->setTemplate('Write a concise summary.')
            ->setScope(Scope::USER);
        $command->user = $user;
        $command->workspace = $workspace;

        $preset = (new CreatePresetCommandHandler($repo, $events, $bus))
            ->handle($command);

        self::assertSame(Scope::USER, $preset->getScope());
        self::assertSame($user, $preset->getUser());
        self::assertSame($workspace, $preset->getWorkspace());
    }

    public function testAnOptionalFieldLeftEmptySaysNothing(): void
    {
        $parser = new ParserService(new PlaceholderFactory());

        // r19: the braces of an empty optional field went to the AI as they were.
        self::assertSame('Brief. ', $parser->fillTemplate('Brief. { contexte | multiline | optional }', []));
        self::assertSame('Brief. ', $parser->fillTemplate('Brief. { contexte | optional }', ['contexte' => '']));
        self::assertSame('Brief. { sujet }', $parser->fillTemplate('Brief. { sujet }', []));
    }
}