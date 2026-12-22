<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Conversation\Application\ConfirmedWhen;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Application\LearningPaths;
use Learning\Domain\Entities\LearningPathEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * A learning path built in the thread (lot 6, palier 4, PR 2): courses of the
 * company in an order, imposed or not. A draft runs at once; published, every
 * member sees it in the catalogue, so it waits for the click of its card.
 */
final class BuildPathTool extends TrainingTool implements ConfirmedWhen
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private LearningPaths $paths,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'build_path';
    }

    public function needsConfirmation(ConversationEntity $conversation, array $input): bool
    {
        return ($input['publish'] ?? false) === true;
    }

    public function publicationIssue(ConversationEntity $conversation, array $input): ?string
    {
        return ($input['publish'] ?? false) === true
            ? $this->paths->publicationIssue($conversation->getWorkspace(), is_array($input['courses'] ?? null) ? $input['courses'] : [])
            : null;
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Assemble un parcours : des formations de l'entreprise dans un ordre, avec un titre. Les identifiants des formations viennent de find_tutorials. "
                . "ordered à true impose l'ordre : une formation ne s'ouvre qu'une fois la précédente terminée. "
                . "Sans publish, le parcours reste un brouillon, fait tout de suite. Avec publish à true, une carte apparaît : seul le clic du créateur le publie, jamais une réponse écrite ; "
                . "toutes ses formations doivent être publiées. Un parcours publié s'attribue ensuite avec assign_course.",
            'input_schema' => $this->schema([
                'title' => ['type' => 'string', 'description' => 'Le titre du parcours.'],
                'description' => ['type' => 'string', 'description' => "À qui il s'adresse, et ce qu'on saura faire à la fin."],
                'courses' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Les identifiants des formations, dans leur ordre.'],
                'ordered' => ['type' => 'boolean', 'description' => "true : l'ordre est imposé ; false par défaut : il est conseillé."],
                'publish' => ['type' => 'boolean', 'description' => 'true : publié après le clic du créateur ; false par défaut : un brouillon.'],
            ], ['title', 'courses']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $workspace = $conversation->getWorkspace();
        $courses = $input['courses'] ?? null;
        if (!is_array($courses) || $courses === []) {
            throw new RuntimeException('Donne au moins une formation, par son identifiant (find_tutorials).');
        }
        $created = $this->paths->create($workspace, $user, is_string($input['title'] ?? null) ? $input['title'] : '');
        $path = $this->paths->find($created['id'], $workspace) ?? throw new RuntimeException("Le parcours n'a pas été créé.");
        try {
            $this->paths->arrange($path, array_values($courses));
            $view = $this->paths->edit($path, array_filter([
                'description' => is_string($input['description'] ?? null) ? $input['description'] : null,
                'ordered' => ($input['ordered'] ?? false) === true,
                'status' => ($input['publish'] ?? false) === true ? LearningPathEntity::PUBLISHED : null,
            ], static fn(mixed $value): bool => $value !== null));
        } catch (\Throwable $refused) {
            // Nothing half made: a path refused leaves nothing behind.
            $this->paths->remove($path);
            throw $refused;
        }

        return [
            'path' => ['id' => $view['id'], 'title' => $view['title'], 'status' => $view['status'], 'ordered' => $view['ordered']],
            'courses' => array_map(static fn(array $c): array => ['id' => $c['id'], 'title' => $c['title'], 'status' => $c['status']], $view['courses']),
            'url' => "/app/paths/{$view['id']}",
            'next' => $view['status'] === LearningPathEntity::PUBLISHED
                ? 'Publié : il peut être attribué avec assign_course.'
                : 'Brouillon : publie-le (build_path avec publish, ou depuis la page du parcours) avant de l’attribuer.',
        ];
    }
}
