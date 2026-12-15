<?php

declare(strict_types=1);

namespace Learning\Domain\Entities;

use Agent\Domain\Entities\MediaAssetEntity;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A lesson of a course (lot 6): one thing to follow, of a kind. A tutorial
 * of the agent points at the video chosen: filmed again, the tutorial does
 * not replace it by itself. A text is written in Markdown; a link is the
 * address of a video or of a page. An audio or a document is a file the
 * creator sent.
 */
#[ORM\Entity]
#[ORM\Table(name: 'lesson')]
#[ORM\Index(name: 'idx_lesson_webinar', columns: ['webinar_id'])]
class LessonEntity implements WorkspaceScoped
{
    public const TUTORIAL = 'tutorial';
    public const TEXT = 'text';
    public const LINK = 'link';
    public const AUDIO = 'audio';
    public const DOCUMENT = 'document';
    public const VIDEO = 'video';
    /** Its questions and rules are in its QuizEntity (palier 3). */
    public const QUIZ = 'quiz';
    /** A live AI webinar (and its post-session replay) embedded in a course (lot 10, PR 4). */
    public const WEBINAR = 'webinar';
    /** Lot 13, PR 13.2: Interactive clickable simulation (DemoBox Mirror Niveau 1). */
    public const SIMULATION = 'simulation';
    /** Lot 17, PR 17.1: AI Oral Roleplay with weighted rubric evaluation. */
    public const ROLEPLAY = 'roleplay';
    /** A planned placeholder lesson (« à produire ») that blocks publication until fulfilled (PR 4). */
    public const PLANNED = 'planned';
    public const TYPES = [self::TUTORIAL, self::TEXT, self::LINK, self::AUDIO, self::DOCUMENT, self::VIDEO, self::QUIZ, self::WEBINAR, self::SIMULATION, self::ROLEPLAY, self::PLANNED];
    /** Concrete (non-planned) lesson kinds a planned slot can be fulfilled into. */
    public const CONCRETE_TYPES = [self::TUTORIAL, self::TEXT, self::LINK, self::AUDIO, self::DOCUMENT, self::VIDEO, self::QUIZ, self::WEBINAR, self::SIMULATION, self::ROLEPLAY];
    /** The kinds whose content is a file the creator sent. */
    public const WITH_FILE = [self::AUDIO, self::DOCUMENT, self::VIDEO];

    public const TITLE_MAX = 120;
    public const BODY_MAX = 60000;
    public const URL_MAX = 2000;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: CourseSectionEntity::class)]
    #[ORM\JoinColumn(name: 'course_section_id', nullable: false, onDelete: 'CASCADE')]
    private CourseSectionEntity $section;

    #[ORM\Column(type: Types::STRING, length: 20)]
    private string $type;

    #[ORM\Column(type: Types::STRING, length: self::TITLE_MAX)]
    private string $title;

    #[ORM\Column(type: Types::INTEGER)]
    private int $position;

    /** The video of a tutorial lesson. The video gone, the lesson goes: there is nothing left to show. */
    #[ORM\ManyToOne(targetEntity: MediaAssetEntity::class)]
    #[ORM\JoinColumn(name: 'media_asset_id', onDelete: 'CASCADE')]
    private ?MediaAssetEntity $video = null;

    /** The Markdown of a text lesson. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $body = null;

    /** The address of a link lesson. */
    #[ORM\Column(type: Types::STRING, length: self::URL_MAX, nullable: true)]
    private ?string $url = null;

    /** The file of an audio or a document lesson. The file gone, the lesson goes with it. */
    #[ORM\ManyToOne(targetEntity: CourseFileEntity::class)]
    #[ORM\JoinColumn(name: 'course_file_id', onDelete: 'CASCADE')]
    private ?CourseFileEntity $file = null;

    /** The live webinar (and its replay) linked to a webinar lesson (lot 10, PR 4). */
    #[ORM\Column(name: 'webinar_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $webinarId = null;

    /** Minimum pass percentage (1..100) for Evaluation mode on `SIMULATION` lessons (default 80). */
    #[ORM\Column(name: 'simulation_pass_percent', type: Types::SMALLINT, nullable: true)]
    private ?int $simulationPassPercent = null;

    /** Whether a learner may take the file of the lesson away: read in the page only, by default. */
    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $downloadable = false;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    public function __construct(CourseSectionEntity $section, string $type, string $title, int $position)
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('A lesson is a tutorial, a text, a link, a video, an audio, a document or a quiz.');
        }
        $this->id = new Id();
        $this->workspace = $section->getWorkspace();
        $this->section = $section;
        $this->type = $type;
        $this->entitle($title);
        $this->position = $position;
        $this->createdAt = $this->updatedAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getSection(): CourseSectionEntity
    {
        return $this->section;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function isPlanned(): bool
    {
        return $this->type === self::PLANNED;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getVideo(): ?MediaAssetEntity
    {
        return $this->video;
    }

    public function getBody(): ?string
    {
        return $this->body;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function getFile(): ?CourseFileEntity
    {
        return $this->file;
    }

    public function getWebinarId(): ?string
    {
        return $this->webinarId;
    }

    public function getSimulationPassPercent(): int
    {
        return $this->simulationPassPercent ?? 80;
    }

    public function setSimulationPassPercent(?int $percent): void
    {
        $this->simulationPassPercent = $percent === null ? 80 : max(1, min(100, $percent));
        $this->updatedAt = new DateTimeImmutable();
    }

    public function showSimulation(MediaAssetEntity $video, ?int $passPercent = 80): void
    {
        $this->video = $video;
        $this->body = null;
        $this->url = null;
        $this->file = null;
        $this->webinarId = null;
        $this->simulationPassPercent = $passPercent === null ? 80 : max(1, min(100, $passPercent));
        $this->updatedAt = new DateTimeImmutable();
    }

    public function isDownloadable(): bool
    {
        return $this->downloadable;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function entitle(string $title): void
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX) {
            throw new InvalidArgumentException('A lesson has a title of ' . self::TITLE_MAX . ' characters at most.');
        }
        $this->title = $title;
        $this->updatedAt = new DateTimeImmutable();
    }

    /** Where it stands: its section, which may be another one of the same course, and its rank. */
    public function place(CourseSectionEntity $section, int $position): void
    {
        $this->section = $section;
        $this->position = $position;
    }

    public function show(MediaAssetEntity $video): void
    {
        $this->only(self::TUTORIAL);
        $this->video = $video;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function write(string $body): void
    {
        $this->only(self::TEXT);
        if (mb_strlen($body) > self::BODY_MAX) {
            throw new InvalidArgumentException('A text has ' . self::BODY_MAX . ' characters at most.');
        }
        $this->body = $body;
        $this->updatedAt = new DateTimeImmutable();
    }

    /** Planning brief for a « à produire » lesson: what video, tutorial or content will fill this slot. */
    public function plan(string $brief): void
    {
        $this->only(self::PLANNED);
        $brief = trim($brief);
        if (mb_strlen($brief) > self::BODY_MAX) {
            throw new InvalidArgumentException('A planning brief has ' . self::BODY_MAX . ' characters at most.');
        }
        $this->body = $brief;
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * Converts a « à produire » placeholder into a concrete lesson in place,
     * keeping its id, section, rank and title intact.
     */
    public function fulfillAs(string $type): void
    {
        $this->only(self::PLANNED);
        if (!in_array($type, self::CONCRETE_TYPES, true)) {
            throw new InvalidArgumentException('A planned lesson must be fulfilled as a tutorial, text, link, video, audio, document or quiz.');
        }
        $this->type = $type;
        if ($type !== self::TEXT) {
            $this->body = null;
        }
        $this->updatedAt = new DateTimeImmutable();
    }

    /** An address in HTTPS only: a page of a lesson never calls out in clear. */
    public function link(string $url): void
    {
        $this->only(self::LINK);
        $url = trim($url);
        $parts = parse_url($url);
        if (
            mb_strlen($url) > self::URL_MAX
            || !is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
        ) {
            throw new InvalidArgumentException('The address of a link starts with https://.');
        }
        $this->url = $url;
        $this->updatedAt = new DateTimeImmutable();
    }

    /** Optional chapter list & Markdown summary attached to a `link` lesson (YouTube/Vimeo/Loom). */
    public function annotateLink(string $body): void
    {
        $this->only(self::LINK);
        $trimmed = trim($body);
        if (mb_strlen($trimmed) > self::BODY_MAX) {
            throw new InvalidArgumentException('A text has ' . self::BODY_MAX . ' characters at most.');
        }
        $this->body = $trimmed === '' ? null : $trimmed;
        $this->updatedAt = new DateTimeImmutable();
    }

    /** The file of an audio or a document lesson: ready, and of the kind of the lesson. */
    public function attach(CourseFileEntity $file): void
    {
        if (!in_array($this->type, self::WITH_FILE, true)) {
            throw new InvalidArgumentException('This lesson has no file.');
        }
        // A video is in a lesson as soon as it is sent: the worker prepares it meanwhile.
        $sent = $file->isReady() || ($file->getKind() === CourseFileEntity::VIDEO && $file->getStatus() === CourseFileEntity::PROCESSING);
        if (!$sent || $file->getKind() !== $this->type) {
            throw new InvalidArgumentException("The file of this lesson is a {$this->type}, sent in full.");
        }
        $this->file = $file;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function allowDownload(bool $downloadable): void
    {
        $this->downloadable = $downloadable;
        $this->updatedAt = new DateTimeImmutable();
    }

    /** Links a live webinar (UUID string) to a `webinar` lesson. */
    public function attachWebinar(string $webinarId): void
    {
        $this->only(self::WEBINAR);
        $clean = trim($webinarId);
        if (preg_match('/\A[0-9a-f-]{36}\z/i', $clean) !== 1) {
            throw new InvalidArgumentException('Identifiant de webinaire invalide.');
        }
        $this->webinarId = strtolower($clean);
        $this->updatedAt = new DateTimeImmutable();
    }

    private function only(string $type): void
    {
        if ($this->type !== $type) {
            throw new InvalidArgumentException("This lesson is not a $type.");
        }
    }
}
