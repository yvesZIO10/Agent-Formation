<?php

declare(strict_types=1);

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Conversation\Application\ConversationEvents;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\CourseSectionEntity;
use Learning\Domain\Entities\LearningPathEntity;
use Learning\Domain\Entities\LearningPathItemEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\SoftwareEntity;
use Learning\Domain\Entities\TutorialEntity;
use Presentation\Jwt\UserJwt;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\Name;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

// This script is piped directly to the isolated container, never served by HTTP.
if (PHP_SAPI !== 'cli' || getenv('DB_NAME') !== 'demobox_load' || getenv('DB_HOST') !== 'db') {
    throw new LogicException('Base de recette attendue.');
}
require 'bootstrap/autoload.php';
$app = require 'bootstrap/app.php';
$em = $app->get(EntityManagerInterface::class);
$app->get(\Shared\Infrastructure\Tenancy\WorkspaceScope::class)->disable();
$persist = static function (object $entity) use ($em): mixed {
    $em->persist($entity);
    return $entity;
};
$identity = static function (string $alias) use ($persist): UserEntity {
    $user = new UserEntity(new Email("$alias@demobox-load.test"), new FirstName('Recette'), new LastName($alias));
    $user->verifyEmail($user->getEmailVerificationToken());
    return $persist($user);
};
$own = $em->getRepository(UserEntity::class)->findOneBy(['email.value' => 'charge-owner@demobox-load.test']);
$file = '/tmp/demobox-charge-fixture.json';
if (!is_file($file) && $own instanceof UserEntity) {
    // /tmp belongs to the container run. Recover deterministic fixture IDs after restarting PHP.
    $db = $em->getConnection();
    $workspace = $db->fetchOne("SELECT BIN_TO_UUID(id) FROM workspace WHERE name='Charge DemoBox'");
    $other = $db->fetchOne("SELECT BIN_TO_UUID(id) FROM workspace WHERE name='Autre société de recette'");
    $params = [$workspace];
    $manifest = [
        'workspace' => $workspace,
        'other' => $other,
        'users' => $db->fetchAllAssociative(<<<'SQL'
            SELECT BIN_TO_UUID(u.id) id, c.id IS NOT NULL creator, BIN_TO_UUID(c.id) thread,
                   (SELECT MIN(e.seq) FROM conversation_event e WHERE e.workspace_id=c.workspace_id AND e.conversation_id=c.id) first_seq
            FROM user u JOIN workspace_membership m ON m.user_id=u.id AND m.workspace_id=UUID_TO_BIN(?)
            LEFT JOIN conversation c ON c.owner_id=u.id AND c.workspace_id=m.workspace_id
            WHERE u.email REGEXP '^charge-[0-9]+@demobox-load[.]test$'
            ORDER BY CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(u.email,'@',1),'-',-1) AS UNSIGNED)
            SQL, $params),
        'courses' => $db->fetchAllAssociative(<<<'SQL'
            SELECT BIN_TO_UUID(c.id) id, BIN_TO_UUID(l.id) lesson
            FROM course c JOIN course_section s ON s.course_id=c.id AND s.workspace_id=c.workspace_id
            JOIN lesson l ON l.course_section_id=s.id AND l.workspace_id=c.workspace_id AND l.position=0
            WHERE c.workspace_id=UUID_TO_BIN(?) AND c.title LIKE 'Accueillir les visiteurs %'
            ORDER BY CAST(SUBSTRING_INDEX(c.title,' ',-1) AS UNSIGNED)
            SQL, $params),
        'paths' => $db->fetchFirstColumn(<<<'SQL'
            SELECT BIN_TO_UUID(id) FROM learning_path WHERE workspace_id=UUID_TO_BIN(?)
            ORDER BY CAST(SUBSTRING_INDEX(title,' ',-1) AS UNSIGNED)
            SQL, $params),
        'media' => $db->fetchOne(<<<'SQL'
            SELECT BIN_TO_UUID(a.id) FROM media_asset a JOIN training_request r ON r.id=a.training_request_id
            WHERE a.workspace_id=UUID_TO_BIN(?) AND r.prompt='Étape du musée 000'
            SQL, $params),
    ];
    if (count($manifest['users']) !== 96 || count($manifest['courses']) !== 120 || count($manifest['paths']) !== 12) {
        throw new LogicException('Données synthétiques incomplètes.');
    }
    file_put_contents($file, json_encode($manifest, JSON_THROW_ON_ERROR));
    chmod($file, 0600);
}
if (!is_file($file)) {
    $em->getConnection()->beginTransaction();
    $owner = $identity('charge-owner');
    $workspace = $owner->createWorkspace(new Name('Charge DemoBox'));
    $software = $persist(new SoftwareEntity($workspace, TrainingSoftware::INGESTED_VIDEO, 'Éditeur de musée'));
    $other = $identity('charge-separate');
    $otherWorkspace = $other->createWorkspace(new Name('Autre société de recette'));
    $em->flush();
    $manifest = [
        'workspace' => (string) $workspace->getId(),
        'other' => (string) $otherWorkspace->getId(),
        'users' => [],
        'courses' => [],
        'paths' => [],
        'media' => '',
    ];
    for ($i = 0; $i < 96; $i++) {
        $creator = $i < 48;
        $user = $identity('charge-' . $i);
        $workspace->addUser($user, $creator ? WorkspaceMembershipRole::CREATOR : WorkspaceMembershipRole::LEARNER);
        $user->setCurrentWorkspace($workspace);
        $thread = $creator ? $persist(new ConversationEntity($workspace, $user, 'Accueil du musée ' . $i)) : null;
        $manifest['users'][] = [
            'id' => (string) $user->getId(),
            'creator' => $creator,
            'thread' => $thread === null ? null : (string) $thread->getId(),
        ];
    }
    $em->flush();
    foreach ($manifest['users'] as &$row) {
        if ($row['thread'] !== null) {
            $thread = $em->find(ConversationEntity::class, new \Shared\Domain\ValueObjects\Id($row['thread']));
            $row['first_seq'] = $app->get(ConversationEvents::class)->append($thread, 'message', ['text' => 'Bienvenue au musée.']);
        }
    }
    unset($row);

    $shape = str_repeat('Une fiche de consigne courte décrit la situation et le geste à accomplir. ', 35);
    for ($i = 0; $i < 600; $i++) {
        $title = sprintf('Étape du musée %03d', $i);
        $request = $persist(new TrainingRequestEntity($workspace, $owner, $title, TrainingSoftware::INGESTED_VIDEO));
        if ($i % 3 === 0) {
            $conversation = $persist(new ConversationEntity($workspace, $owner, $title));
            $conversation->attach($request);
        } elseif ($i % 3 === 1) {
            $request->entitle($title);
        } else {
            $filed = $persist(new TutorialEntity($request, $title, $software));
            if ($i % 10 === 2) {
                $filed->archive(true);
            }
        }
        $asset = $persist(new MediaAssetEntity(null, 800_000, hash('sha256', $title), 12000, [['step' => 1, 'start_ms' => 0, 'end_ms' => 12000]], $request));
        $asset->narrate(['video_vision' => ['summary' => $shape, 'source_duration_ms' => 12000]]);
        $asset->ready(['poster' => 'poster.jpg'], '', 12000);
        if ($i === 0) {
            $manifest['media'] = (string) $asset->getId();
        }
        if (($i + 1) % 40 === 0) {
            $em->flush();
            $em->clear();
            $owner = $em->find(UserEntity::class, $owner->getId());
            $workspace = $em->find(\Workspace\Domain\Entities\WorkspaceEntity::class, $workspace->getId());
            $software = $em->find(SoftwareEntity::class, $software->getId());
        }
    }

    $courses = [];
    for ($i = 0; $i < 120; $i++) {
        $course = $persist(new CourseEntity($workspace, $owner, 'Accueillir les visiteurs ' . $i, 'fr-FR'));
        $section = $persist(new CourseSectionEntity($course, 'Mise en pratique', 0));
        $first = '';
        for ($j = 0; $j < 5; $j++) {
            $lesson = $persist(new LessonEntity($section, LessonEntity::TEXT, "Consigne $j", $j));
            $lesson->write("## Visite $i\n\n" . $shape);
            if ($j === 0) {
                $first = (string) $lesson->getId();
            }
        }
        $course->publish($owner);
        $courses[] = $course;
        $manifest['courses'][] = ['id' => (string) $course->getId(), 'lesson' => $first];
    }

    for ($i = 0; $i < 12; $i++) {
        $path = $persist(new LearningPathEntity($workspace, $owner, 'Accueil du musée ' . $i));
        $path->order(true);
        $path->publish();
        for ($j = 0; $j < 10; $j++) {
            $persist(new LearningPathItemEntity($path, $courses[$i * 10 + $j], $j));
        }
        $manifest['paths'][] = (string) $path->getId();
    }
    $em->flush();
    $em->getConnection()->commit();
    file_put_contents($file, json_encode($manifest, JSON_THROW_ON_ERROR));
    chmod($file, 0600);
    $own = $owner;
}
$manifest = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
$manifest['manager'] = ['token' => (new UserJwt($own, 3600))->getJwtString()];
foreach ($manifest['users'] as &$row) {
    $user = $em->find(UserEntity::class, new \Shared\Domain\ValueObjects\Id($row['id']));
    $row['token'] = (new UserJwt($user, 3600))->getJwtString();
}
unset($row);
echo json_encode($manifest, JSON_THROW_ON_ERROR);
