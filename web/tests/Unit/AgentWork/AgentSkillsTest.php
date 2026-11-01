<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;

use AgentWork\Application\{AgentComposition, AgentManagedResources, AgentSkills};
use AgentWork\Domain\{MissionException, Provider};
use AgentWork\Infrastructure\Anthropic\ManagedAgentsClient;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\FileSystem\PrivateStorage;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\Fixtures;
use User\Domain\ValueObjects\Role;

/** Une compétence déposée une fois, publiée chez Claude et chez OpenAI (décision du 27/09). */
final class AgentSkillsTest extends TestCase
{
    private MissionStore $store;
    private $user;
    /** @var list<string> */
    private array $calls = [];
    private PrivateStorage $storage;
    private string $root;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->store = new MissionStore($db);
        [$this->user] = Fixtures::userAndWorkspace();
        $this->user->setRole(Role::ADMIN);
        $this->root = sys_get_temp_dir() . '/skills-' . bin2hex(random_bytes(4));
        $this->storage = new PrivateStorage(new LocalFilesystemAdapter($this->root));
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach (is_dir($this->root) ? $files : [] as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
        @rmdir($this->root);
    }

    private static function zip(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new \ZipArchive(); $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) { $zip->addFromString($name, $content); }
        $zip->close();
        $bytes = file_get_contents($path); unlink($path);
        return $bytes;
    }

    private static function report(string $body = 'Mets le rapport en forme.'): string
    {
        return self::zip(['report-format/SKILL.md' => "---\nname: report-format\ndescription: Met un rapport en forme selon la charte.\n---\n\n" . $body,
            'report-format/assets/template.md' => '# Titre']);
    }

    private function skills(): AgentSkills
    {
        $claude = new MockHttpClient(function ($method, $url) {
            $this->calls[] = 'claude ' . $method . ' ' . parse_url($url, PHP_URL_PATH);
            if ($method === 'GET') { return new MockResponse('{"data":[{"id":"docx","display_name":"docx","latest_version_id":"skver_d1","source":{"type":"anthropic"}}],"next_page":null}'); }
            return str_ends_with($url, '/versions')
                ? new MockResponse('{"id":"skillver_2","skill_id":"skill_01","type":"skill_version"}')
                : new MockResponse('{"id":"skill_01","latest_version_id":"skillver_1","type":"skill"}');
        });
        return new AgentSkills($this->store, new AgentManagedResources($this->store), new ManagedAgentsClient($claude, 'test'), $this->storage);
    }

    public function testTheArchiveMustBeOneFolderWithASkillManifest(): void
    {
        self::assertSame(['name' => 'report-format', 'description' => 'Met un rapport en forme selon la charte.'],
            array_diff_key(AgentSkills::manifest(self::report()), ['sha256' => true]));
        foreach ([
            'invalid_skill_archive' => 'not a zip',
            'skill_archive_needs_one_folder_with_skill_md' => self::zip(['SKILL.md' => "---\nname: a\ndescription: b\n---"]),
            'skill_front_matter_missing' => self::zip(['a/SKILL.md' => 'Pas de front matter.']),
            'skill_name_invalid' => self::zip(['a/SKILL.md' => "---\nname: Mise en forme\ndescription: b\n---"]),
        ] as $reason => $zip) {
            try { AgentSkills::manifest($zip); self::fail($reason); }
            catch (MissionException $e) { self::assertSame($reason, $e->reason); }
        }
    }

    public function testOneUploadIsPublishedAtBothEnginesAndOffersOneEntryPerEngine(): void
    {
        $skill = $this->skills()->upload($this->user, self::report(), 'upload-1');
        self::assertSame([], $skill['failures']);
        self::assertSame(['claude POST /v1/skills'], $this->calls);
        self::assertSame(['type' => 'custom', 'skill_id' => 'skill_01', 'version' => 'skillver_1'], $skill['definition']['targets'][Provider::ANTHROPIC]);
        $sandbox = $skill['definition']['targets'][Provider::OPENAI];
        self::assertSame(['sandbox', 'report-format'], [$sandbox['type'], $sandbox['name']]);

        // OpenAI's Agents API discovers the folder in the sandbox, not through /v1/skills.
        $environment = $this->skills()->sandboxEnvironment(['type' => 'openai_hosted', 'skills' => [$sandbox]]);
        self::assertSame(['/workspace/skills'], $environment['capability_directories']);
        self::assertArrayNotHasKey('skills', $environment);
        self::assertSame(['/workspace/skills/report-format/SKILL.md', '/workspace/skills/report-format/assets/template.md'], array_column($environment['files'], 'path'));
        self::assertSame('# Titre', base64_decode($environment['files'][1]['data']));
        self::assertSame('Met un rapport en forme selon la charte.', $skill['description']);

        // A double click returns the same skill without a second upload.
        self::assertSame($skill['id'], $this->skills()->upload($this->user, self::report(), 'upload-1')['id']);
        self::assertCount(1, $this->calls);

        $catalogue = (new AgentComposition(new RuntimeProfile([]), $this->store))->resources();
        self::assertSame(Provider::ANTHROPIC, $catalogue['managed:' . $skill['id'] . '@' . Provider::ANTHROPIC]['provider']);
        self::assertSame($skill['definition']['targets'][Provider::OPENAI], $catalogue['managed:' . $skill['id'] . '@' . Provider::OPENAI]['value']);
    }

    public function testANewArchiveIsANewVersionOfTheSameSkill(): void
    {
        $first = $this->skills()->upload($this->user, self::report(), 'upload-1');
        $this->calls = [];
        $second = $this->skills()->upload($this->user, self::report('Nouvelle charte.'), 'upload-2', $first['id'], $first['revision']);
        self::assertSame(['claude POST /v1/skills/skill_01/versions'], $this->calls);
        self::assertSame('skillver_2', $second['definition']['targets'][Provider::ANTHROPIC]['version']);
        self::assertNotSame($first['definition']['targets'][Provider::OPENAI]['archive'], $second['definition']['targets'][Provider::OPENAI]['archive']);
        self::assertSame($first['id'], $second['previous_version_id']);
        $catalogue = (new AgentComposition(new RuntimeProfile([]), $this->store))->resources();
        self::assertSame('managed:' . $second['id'] . '@' . Provider::ANTHROPIC, $catalogue['managed:' . $first['id'] . '@' . Provider::ANTHROPIC]['replaced_by']);

        try { $this->skills()->upload($this->user, self::zip(['other/SKILL.md' => "---\nname: other\ndescription: b\n---"]), 'upload-3', $second['id'], $second['revision']); self::fail(); }
        catch (MissionException $e) { self::assertSame('skill_name_changed', $e->reason); }
    }

    public function testAnthropicDocumentSkillsAreAddedOncePinnedToTheirVersion(): void
    {
        $added = $this->skills()->importAnthropicSkills($this->user);
        self::assertSame(['Word (docx)'], array_column($added, 'name'));
        self::assertSame(['type' => 'anthropic', 'skill_id' => 'docx', 'version' => 'skver_d1'], $added[0]['definition']);
        self::assertSame([], $this->skills()->importAnthropicSkills($this->user));
    }

    public function testASkillTooBigForOpenAisSandboxIsKeptForClaudeOnly(): void
    {
        $files = ['big/SKILL.md' => "---\nname: big\ndescription: Beaucoup de fichiers.\n---"];
        for ($i = 0; $i < 45; $i++) { $files['big/ref/' . $i . '.md'] = 'x'; }
        $skill = $this->skills()->upload($this->user, self::zip($files), 'upload-1');
        self::assertSame(['openai_agents' => 'skill_too_large_for_openai_sandbox'], $skill['failures']);
        self::assertSame([Provider::ANTHROPIC], array_keys($skill['definition']['targets']));
    }
}
