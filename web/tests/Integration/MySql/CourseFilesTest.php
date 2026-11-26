<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Learning\Application\CourseFiles;

/**
 * Lot 6, palier 1 : the files of the courses. A creator sends an audio, a
 * PDF or an attachment piece by piece through the platform; the storage of
 * the company counts it and gets it back when the file goes; what the bytes
 * are is read from them. A lesson shows a file, read back under the address
 * of the platform. A learner sends and reads nothing here, and another
 * company finds nothing of it.
 */
final class CourseFilesTest extends AgentTestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    /** A WAV of one silent second's header: what `finfo` reads as an audio. */
    private const WAV = 'RIFF' . "\x24\x00\x00\x00" . 'WAVEfmt ' . "\x10\x00\x00\x00\x01\x00\x01\x00\x44\xAC\x00\x00\x88\x58\x01\x00\x02\x00\x10\x00" . 'data' . "\x00\x00\x00\x00";

    /** The head of an MP4, what `finfo` reads as a video. */
    private const MP4 = "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2avc1mp41\x00\x00\x00\x08free";

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    public function testAFileIsSentPieceByPieceCountedAndReadBack(): void
    {
        // More than one piece: a PDF of a piece and a few bytes.
        $bytes = str_pad(self::PDF, CourseFiles::PART_BYTES + 10, ' ');
        $before = $this->stored();
        $started = $this->request('POST', "$this->base/course-files", $this->c->creator, ['kind' => 'document', 'name' => 'C:\\Users\\moi\\Guide de saisie.pdf', 'size' => strlen($bytes)]);
        self::assertSame(201, $started->getStatusCode(), (string) $started->getBody());
        $file = $this->json($started)['data'];
        self::assertSame(['Guide de saisie.pdf', 'uploading', 2, CourseFiles::PART_BYTES], [$file['name'], $file['status'], $file['parts'], $file['part_size']], 'a name, never a path');
        self::assertSame($before + strlen($bytes), $this->stored(), 'counted before the first piece');
        $path = "$this->base/course-files/{$file['id']}";

        self::assertSame(404, $this->request('GET', "$path/content", $this->c->creator)->getStatusCode(), 'nothing to read yet');
        self::assertSame(422, $this->request('POST', "$path/complete", $this->c->creator)->getStatusCode(), 'pieces are missing');
        $raw = ['Content-Type' => 'application/octet-stream'];
        self::assertSame(422, $this->request('PUT', "$path/parts/1", $this->c->creator, 'trop court', $raw)->getStatusCode(), 'a piece is full but the last');
        self::assertSame(422, $this->request('PUT', "$path/parts/3", $this->c->creator, 'x', $raw)->getStatusCode());
        self::assertSame(204, $this->request('PUT', "$path/parts/1", $this->c->creator, substr($bytes, 0, CourseFiles::PART_BYTES), $raw)->getStatusCode());
        self::assertSame(204, $this->request('PUT', "$path/parts/2", $this->c->creator, substr($bytes, CourseFiles::PART_BYTES), $raw)->getStatusCode());

        $done = $this->request('POST', "$path/complete", $this->c->creator);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        self::assertSame(['ready', 'application/pdf'], [$this->json($done)['data']['status'], $this->json($done)['data']['mime']]);
        self::assertSame(200, $this->request('POST', "$path/complete", $this->c->creator)->getStatusCode(), 'asked twice, done once');
        self::assertSame(422, $this->request('PUT', "$path/parts/1", $this->c->creator, 'x', $raw)->getStatusCode(), 'nothing is written over a ready file');

        // Read back whole, then the range a player asks for.
        $whole = $this->request('GET', "$path/content", $this->c->creator);
        self::assertSame(200, $whole->getStatusCode());
        self::assertSame($bytes, (string) $whole->getBody());
        self::assertSame(
            ['application/pdf', "inline; filename*=UTF-8''Guide%20de%20saisie.pdf", 'nosniff', 'bytes'],
            [$whole->getHeaderLine('Content-Type'), $whole->getHeaderLine('Content-Disposition'), $whole->getHeaderLine('X-Content-Type-Options'), $whole->getHeaderLine('Accept-Ranges')],
        );
        self::assertStringContainsString("default-src 'none'", $whole->getHeaderLine('Content-Security-Policy'));
        $range = $this->request('GET', "$path/content", $this->c->creator, [], ['Range' => 'bytes=0-7']);
        self::assertSame([206, '%PDF-1.4', 'bytes 0-7/' . strlen($bytes)], [$range->getStatusCode(), (string) $range->getBody(), $range->getHeaderLine('Content-Range')]);
        self::assertStringStartsWith('attachment;', $this->request('GET', "$path/content?download=1", $this->c->creator)->getHeaderLine('Content-Disposition'));

        // Gone: its bytes leave the bucket and the count.
        self::assertSame(204, $this->request('DELETE', $path, $this->c->creator)->getStatusCode());
        self::assertSame($before, $this->stored());
        self::assertSame(404, $this->request('GET', "$path/content", $this->c->creator)->getStatusCode());
    }

    public function testWhatAFileIsIsReadFromItsBytes(): void
    {
        $before = $this->stored();
        $refusedAtOnce = [
            ['kind' => 'video', 'name' => 'film.avi', 'size' => 10],
            ['kind' => 'video', 'name' => 'long.mp4', 'size' => 2048 * 1024 * 1024 + 1],
            ['kind' => 'image', 'name' => 'photo.png', 'size' => 10],
            ['kind' => 'document', 'name' => 'notes.docx', 'size' => 10],
            ['kind' => 'audio', 'name' => 'son.pdf', 'size' => 10],
            ['kind' => 'attachment', 'name' => 'installe.exe', 'size' => 10],
            ['kind' => 'attachment', 'name' => 'script.PS1', 'size' => 10],
            ['kind' => 'document', 'name' => 'vide.pdf', 'size' => 0],
            ['kind' => 'document', 'name' => 'gros.pdf', 'size' => 100 * 1024 * 1024 + 1],
            ['kind' => 'audio', 'name' => 'long.mp3', 'size' => 200 * 1024 * 1024 + 1],
            ['kind' => 'document', 'name' => '', 'size' => 10],
            ['kind' => 'document', 'name' => 'guide.pdf', 'size' => '10'],
        ];
        foreach ($refusedAtOnce as $announced) {
            self::assertSame(422, $this->request('POST', "$this->base/course-files", $this->c->creator, $announced)->getStatusCode(), json_encode($announced));
        }
        self::assertSame($before, $this->stored(), 'nothing counted for a file refused at once');

        // The name lies: a PDF that is not one, an audio that is a PDF, a programme named as a text.
        foreach ([['document', 'faux.pdf', 'Ceci est du texte.'], ['audio', 'faux.mp3', self::PDF], ['attachment', 'notes.txt', "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xFF\xFF\x00\x00" . str_repeat("\x00", 64)]] as [$kind, $name, $bytes]) {
            $id = $this->json($this->request('POST', "$this->base/course-files", $this->c->creator, ['kind' => $kind, 'name' => $name, 'size' => strlen($bytes)]))['data']['id'];
            $this->request('PUT', "$this->base/course-files/$id/parts/1", $this->c->creator, $bytes, ['Content-Type' => 'application/octet-stream']);
            $refused = $this->request('POST', "$this->base/course-files/$id/complete", $this->c->creator);
            self::assertSame(422, $refused->getStatusCode(), "$name: " . $refused->getBody());
            self::assertSame(404, $this->request('GET', "$this->base/course-files/$id/content", $this->c->creator)->getStatusCode(), "$name is thrown away");
        }
        self::assertSame($before, $this->stored(), 'and its place given back');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM course_file'));

        // An attachment is a download, shut in a sandbox.
        $zip = $this->send('attachment', 'Modèles.zip', "PK\x03\x04" . str_repeat("\x00", 40));
        $got = $this->request('GET', "$this->base/course-files/$zip/content", $this->c->creator);
        self::assertSame(['application/octet-stream', "attachment; filename*=UTF-8''Mod%C3%A8les.zip"], [$got->getHeaderLine('Content-Type'), $got->getHeaderLine('Content-Disposition')]);
        self::assertStringContainsString('sandbox', $got->getHeaderLine('Content-Security-Policy'));
    }

    public function testALessonShowsAFileAndCarriesAttachments(): void
    {
        $before = $this->stored();
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Avec des fichiers']))['data'];
        $path = "$this->base/courses/{$course['id']}";
        $section = $course['sections'][0]['id'];

        $audio = $this->send('audio', 'Mot du directeur.wav', self::WAV, ['duration_ms' => 65_000]);
        $pdf = $this->send('document', 'Procédure.pdf', self::PDF);
        $view = $this->json($this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'audio', 'file_id' => $audio]))['data'];
        $lesson = $view['sections'][0]['lessons'][0];
        self::assertSame(
            ['audio', 'Mot du directeur', 'Mot du directeur.wav', 65_000, false],
            [$lesson['type'], $lesson['title'], $lesson['file']['name'], $lesson['duration_ms'], $lesson['downloadable']],
            'the title is the name of the file, read in the page only by default',
        );
        self::assertSame(65_000, $view['duration_ms'], 'the course lasts what its lessons last');

        $view = $this->json($this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'document', 'title' => 'La procédure', 'file_id' => $pdf, 'downloadable' => true]))['data'];
        $document = $view['sections'][0]['lessons'][1];
        self::assertSame(['La procédure', true, 'application/pdf'], [$document['title'], $document['downloadable'], $document['file']['mime']]);

        // A file is of the kind of its lesson, in one lesson only, and never left hanging.
        $lessons = "$path/sections/$section/lessons";
        self::assertSame(422, $this->request('POST', $lessons, $this->c->creator, ['type' => 'audio', 'file_id' => $pdf])->getStatusCode(), 'a PDF is not an audio');
        self::assertSame(422, $this->request('POST', $lessons, $this->c->creator, ['type' => 'document', 'title' => 'Bis', 'file_id' => $pdf])->getStatusCode(), 'one file, one lesson');
        self::assertSame(422, $this->request('POST', $lessons, $this->c->creator, ['type' => 'document', 'title' => 'Sans fichier'])->getStatusCode());
        self::assertSame(422, $this->request('DELETE', "$this->base/course-files/$pdf", $this->c->creator)->getStatusCode(), 'a file in a lesson is not removed under it');
        self::assertSame(422, $this->request('PATCH', "$path/lessons/{$document['id']}", $this->c->creator, ['downloadable' => 'oui'])->getStatusCode());

        // Attachments, on any lesson.
        $zip = $this->send('attachment', 'Modèles.zip', "PK\x03\x04" . str_repeat("\x00", 40));
        $joined = $this->request('POST', "$path/lessons/{$lesson['id']}/resources", $this->c->creator, ['file_id' => $zip]);
        self::assertSame(201, $joined->getStatusCode(), (string) $joined->getBody());
        $resource = $this->json($joined)['data']['sections'][0]['lessons'][0]['resources'][0];
        self::assertSame('Modèles.zip', $resource['file']['name']);
        self::assertSame(422, $this->request('POST', "$path/lessons/{$document['id']}/resources", $this->c->creator, ['file_id' => $zip])->getStatusCode(), 'joined once');
        self::assertSame(422, $this->request('POST', "$path/lessons/{$lesson['id']}/resources", $this->c->creator, ['file_id' => $pdf])->getStatusCode(), 'a lesson file is not an attachment');

        // A file replaced leaves; a resource removed leaves; the course deleted, everything leaves.
        $other = $this->send('document', 'Procédure v2.pdf', self::PDF . ' ');
        $this->request('PATCH', "$path/lessons/{$document['id']}", $this->c->creator, ['file_id' => $other]);
        self::assertSame(404, $this->request('GET', "$this->base/course-files/$pdf/content", $this->c->creator)->getStatusCode(), 'the former file is gone');
        $this->request('DELETE', "$path/lessons/{$lesson['id']}/resources/{$resource['id']}", $this->c->creator);
        self::assertSame(404, $this->request('GET', "$this->base/course-files/$zip/content", $this->c->creator)->getStatusCode());
        self::assertSame($before + strlen(self::WAV) + strlen(self::PDF) + 1, $this->stored(), 'what is left is what is shown');

        $gone = $this->request("DELETE", $path, $this->c->creator); self::assertSame(204, $gone->getStatusCode(), (string) $gone->getBody());
        self::assertSame($before, $this->stored(), 'the course gone, its files and their place too');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM course_file'));
    }

    public function testACourseHasAnImageDrawnAgainByThePlatform(): void
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Illustrée']))['data'];
        $path = "$this->base/courses/{$course['id']}";
        self::assertSame([false, null], [$course['has_image'], $course['poster_url']]);

        $upload = static fn(string $bytes): array => ['image' => new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, 'image')];
        self::assertSame(422, $this->request('POST', "$path/image", $this->c->creator, [], [], $upload(self::PDF))->getStatusCode(), 'a PDF is not an image');
        self::assertSame(422, $this->request('POST', "$path/image", $this->c->creator)->getStatusCode(), 'an image is expected');

        $sent = $this->request('POST', "$path/image", $this->c->creator, [], [], $upload(CompanyLogoTest::image('png', 2560, 1440)));
        self::assertSame(200, $sent->getStatusCode(), (string) $sent->getBody());
        $shown = $this->json($sent)['data'];
        self::assertTrue($shown['has_image']);
        $jpeg = (string) (new \GuzzleHttp\Client())->get($shown['poster_url'])->getBody();
        $size = getimagesizefromstring($jpeg);
        self::assertSame([1280, 720, 'image/jpeg'], [$size[0], $size[1], $size['mime']], 'drawn again, never served as it came');
        self::assertTrue($this->json($this->request('GET', "$this->base/courses", $this->c->creator))['data'][0]['has_image']);

        $removed = $this->json($this->request('DELETE', "$path/image", $this->c->creator))['data'];
        self::assertSame([false, null], [$removed['has_image'], $removed['poster_url']]);
    }

    public function testTheStorageOfTheCompanyIsACap(): void
    {
        $id = $this->c->workspace->getId()->getValue()->getBytes();
        // The plan of the test company: 1 000 bytes for each of its creator seats.
        $this->connection()->executeStatement('UPDATE plan_snapshot SET storage_cap_bytes = 1000');
        $seats = (int) $this->connection()->fetchOne('SELECT COALESCE(creator_seats, 1) FROM subscription WHERE workspace_id = ?', [$id]);
        $cap = 1000 * max(1, $seats);
        $this->send('document', 'Petit.pdf', self::PDF);
        $this->connection()->executeStatement('UPDATE workspace_usage SET storage_bytes = ? WHERE workspace_id = ?', [$cap - 5, $id]);

        $full = $this->request('POST', "$this->base/course-files", $this->c->creator, ['kind' => 'document', 'name' => 'Trop.pdf', 'size' => 6]);
        self::assertSame(409, $full->getStatusCode(), (string) $full->getBody());
        self::assertSame('storage_full', $this->json($full)['error']['code'] ?? $this->json($full)['code'] ?? null);
        self::assertSame(201, $this->request('POST', "$this->base/course-files", $this->c->creator, ['kind' => 'document', 'name' => 'Juste.pdf', 'size' => 5])->getStatusCode(), 'what fits is taken');
    }

    public function testALearnerSendsNothingAndAnotherCompanyFindsNothing(): void
    {
        $pdf = $this->send('document', 'Procédure.pdf', self::PDF);
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'À nous']))['data'];
        $path = "$this->base/courses/{$course['id']}";
        $lesson = $this->json($this->request('POST', "$path/sections/{$course['sections'][0]['id']}/lessons", $this->c->creator, ['type' => 'text', 'title' => 'T']))['data']['sections'][0]['lessons'][0]['id'];
        $zip = $this->send('attachment', 'Modèles.zip', "PK\x03\x04" . str_repeat("\x00", 40));
        $resource = $this->json($this->request('POST', "$path/lessons/$lesson/resources", $this->c->creator, ['file_id' => $zip]))['data']['sections'][0]['lessons'][0]['resources'][0]['id'];
        $before = $this->stored();

        $closed = [
            ['POST', "$this->base/course-files", ['kind' => 'document', 'name' => 'a.pdf', 'size' => 5]],
            ['PUT', "$this->base/course-files/$pdf/parts/1", 'x'],
            ['POST', "$this->base/course-files/$pdf/complete", []],
            ['GET', "$this->base/course-files/$pdf/content", []],
            ['DELETE', "$this->base/course-files/$pdf", []],
            ['POST', "$path/lessons/$lesson/resources", ['file_id' => $pdf]],
            ['DELETE', "$path/lessons/$lesson/resources/$resource", []],
            ['POST', "$path/image", []],
            ['DELETE', "$path/image", []],
        ];
        $other = $this->company('autre');
        foreach ($closed as [$method, $ours, $body]) {
            // A learner reads a file through a course they may follow (palier 2): this one is in a draft.
            self::assertSame($method === 'GET' ? 404 : 403, $this->request($method, $ours, $this->c->learner, $body)->getStatusCode(), "learner: $method $ours");
            self::assertSame(401, $this->request($method, $ours, null, $body)->getStatusCode(), "anonymous: $method $ours");
            self::assertSame(404, $this->request($method, $ours, $other->creator, $body)->getStatusCode(), "another company, our address: $method $ours");
            if ($method !== 'POST' || !str_ends_with($ours, '/course-files')) {
                $through = str_replace($this->c->id(), $other->id(), $ours);
                self::assertSame(404, $this->request($method, $through, $other->creator, $body)->getStatusCode(), "another company, their address: $method $ours");
            }
        }

        // Their own lesson takes neither our file nor our attachment.
        $theirs = "/api/workspaces/{$other->id()}";
        $their = $this->json($this->request('POST', "$theirs/courses", $other->creator, ['title' => 'La leur']))['data'];
        $lessons = "$theirs/courses/{$their['id']}/sections/{$their['sections'][0]['id']}/lessons";
        self::assertSame(422, $this->request('POST', $lessons, $other->creator, ['type' => 'document', 'title' => 'Volé', 'file_id' => $pdf])->getStatusCode());
        $theirLesson = $this->json($this->request('POST', $lessons, $other->creator, ['type' => 'text', 'title' => 'T']))['data']['sections'][0]['lessons'][0]['id'];
        self::assertSame(422, $this->request('POST', "$theirs/courses/{$their['id']}/lessons/$theirLesson/resources", $other->creator, ['file_id' => $zip])->getStatusCode());

        self::assertSame($before, $this->stored(), 'nothing of ours moved');
        self::assertSame(self::PDF, (string) $this->request('GET', "$this->base/course-files/$pdf/content", $this->c->creator)->getBody());
    }

    public function testAVideoIsPreparedByTheWorkerAndPlayedAsATutorial(): void
    {
        $worker = ['Authorization' => 'Bearer ' . trim((string) ($_ENV['MEDIA_WORKER_TOKEN'] ?? getenv('MEDIA_WORKER_TOKEN')))];
        // Two pieces, so that the hash goes on from one request to the next.
        $bytes = str_pad(self::MP4, CourseFiles::PART_BYTES + 100, "\x00");
        $before = $this->stored();
        $file = $this->json($this->request('POST', "$this->base/course-files", $this->c->creator, ['kind' => 'video', 'name' => 'Mot du directeur.mov', 'size' => strlen($bytes)]))['data'];
        $path = "$this->base/course-files/{$file['id']}";
        $raw = ['Content-Type' => 'application/octet-stream'];
        self::assertSame(422, $this->request('PUT', "$path/parts/2", $this->c->creator, substr($bytes, CourseFiles::PART_BYTES), $raw)->getStatusCode(), 'one piece after the other');
        $this->request('PUT', "$path/parts/1", $this->c->creator, substr($bytes, 0, CourseFiles::PART_BYTES), $raw);
        $this->request('PUT', "$path/parts/2", $this->c->creator, substr($bytes, CourseFiles::PART_BYTES), $raw);
        $sent = $this->json($this->request('POST', "$path/complete", $this->c->creator))['data'];
        self::assertSame(['processing', 'video/mp4'], [$sent['status'], $sent['mime']], 'sent, the worker prepares it');
        self::assertSame($before + strlen($bytes), $this->stored());

        // In a lesson at once; the course waits for it to be published.
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'En vidéo']))['data'];
        $coursePath = "$this->base/courses/{$course['id']}";
        $lesson = $this->json($this->request('POST', "$coursePath/sections/{$course['sections'][0]['id']}/lessons", $this->c->creator, ['type' => 'video', 'file_id' => $file['id']]))['data']['sections'][0]['lessons'][0];
        self::assertSame(['video', 'Mot du directeur', 'processing', null], [$lesson['type'], $lesson['title'], $lesson['file']['status'], $lesson['poster_url']]);
        self::assertSame(422, $this->request('PATCH', $coursePath, $this->c->creator, ['status' => 'published'])->getStatusCode(), 'not before its video is ready');
        self::assertSame(404, $this->request('GET', "$path/hls/master", $this->c->creator)->getStatusCode(), 'nothing to play yet');

        // The worker takes it as a video of the agent: the same job, the hash the platform made.
        $job = $this->json($this->request('POST', '/api/media-worker/jobs/next', null, '{}', $worker));
        self::assertSame([$file['id'], 1, strlen($bytes), hash('sha256', $bytes), []], [$job['id'], $job['attempt'], $job['size'], $job['sha256'], $job['chapters']]);
        self::assertSame($bytes, (string) (new \GuzzleHttp\Client())->get($job['source_url'])->getBody(), 'the source, whole');
        self::assertSame(204, $this->request('POST', '/api/media-worker/jobs/next', null, '{}', $worker)->getStatusCode(), 'taken once');
        $urls = $this->json($this->request('POST', "/api/media-worker/jobs/{$file['id']}/uploads", null, ['files' => ['720p.m3u8', '720p_0000.ts', 'poster.jpg']], $worker))['urls'];
        $http = new \GuzzleHttp\Client();
        $http->put($urls['720p.m3u8'], ['body' => "#EXTM3U\n#EXT-X-KEY:METHOD=AES-128,URI=\"key\",IV=0x00112233445566778899aabbccddeeff\n#EXTINF:4.0,\n720p_0000.ts\n#EXTINF:4.0,\nhttp://ailleurs.example/vol.ts\n#EXT-X-ENDLIST\n"]);
        $http->put($urls['720p_0000.ts'], ['body' => 'segment chiffré']);
        $http->put($urls['poster.jpg'], ['body' => 'jpeg']);
        $key = random_bytes(16);
        self::assertSame(422, $this->request('POST', "/api/media-worker/jobs/{$file['id']}/complete", null, ['key' => base64_encode($key), 'renditions' => [['playlist' => 'absent.m3u8', 'height' => 720]]], $worker)->getStatusCode());
        $done = $this->request('POST', "/api/media-worker/jobs/{$file['id']}/complete", null, [
            'duration_ms' => 42_000, 'key' => base64_encode($key), 'poster' => 'poster.jpg',
            'renditions' => [['playlist' => '720p.m3u8', 'height' => 720, 'width' => 1280, 'bandwidth' => 800_000]],
        ], $worker);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());

        // Played as a tutorial: the heights, one height with its segments signed, the key from the platform.
        $master = $this->request('GET', "$path/hls/master", $this->c->creator);
        self::assertSame("#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-STREAM-INF:BANDWIDTH=800000,RESOLUTION=1280x720\n720p\n", (string) $master->getBody());
        self::assertStringContainsString('no-store', $master->getHeaderLine('Cache-Control'));
        $height = (string) $this->request('GET', "$path/hls/720p", $this->c->creator)->getBody();
        self::assertStringContainsString("URI=\"$path/key\"", $height);
        self::assertStringContainsString('X-Amz-Signature', $height);
        self::assertStringNotContainsString('ailleurs.example', $height, 'nothing in a playlist points elsewhere');
        self::assertSame($key, (string) $this->request('GET', "$path/key", $this->c->creator)->getBody());
        self::assertSame(404, $this->request('GET', "$path/hls/1080p", $this->c->creator)->getStatusCode());
        self::assertSame(404, $this->request('GET', "$path/content", $this->c->creator)->getStatusCode(), 'a video is never handed over whole');

        $ready = $this->json($this->request('GET', $coursePath, $this->c->creator))['data'];
        self::assertSame(['ready', 42_000], [$ready['sections'][0]['lessons'][0]['file']['status'], $ready['sections'][0]['lessons'][0]['duration_ms']]);
        self::assertStringContainsString('X-Amz-Signature', (string) $ready['sections'][0]['lessons'][0]['poster_url']);
        self::assertSame(42_000, $ready['duration_ms']);
        self::assertSame('published', $this->json($this->request('PATCH', $coursePath, $this->c->creator, ['status' => 'published']))['data']['status']);

        // A learner plays it while its course is published (palier 2); another company plays nothing of it.
        $other = $this->company('autre');
        foreach (["$path/hls/master", "$path/hls/720p", "$path/key"] as $address) {
            self::assertSame(200, $this->request('GET', $address, $this->c->learner)->getStatusCode(), $address);
            self::assertSame(404, $this->request('GET', $address, $other->creator)->getStatusCode(), $address);
            self::assertSame(404, $this->request('GET', str_replace($this->c->id(), $other->id(), $address), $other->creator)->getStatusCode(), $address);
        }
        $this->request('PATCH', $coursePath, $this->c->creator, ['status' => 'draft']);
        self::assertSame(404, $this->request('GET', "$path/key", $this->c->learner)->getStatusCode(), 'back in draft, closed again');
    }

    public function testAVideoTheWorkerCannotPrepareGivesItsPlaceBack(): void
    {
        $worker = ['Authorization' => 'Bearer ' . trim((string) ($_ENV['MEDIA_WORKER_TOKEN'] ?? getenv('MEDIA_WORKER_TOKEN')))];
        $before = $this->stored();
        $id = $this->send('video', 'Abîmée.mp4', self::MP4);
        foreach ([1, 2, 3] as $attempt) {
            $job = $this->json($this->request('POST', '/api/media-worker/jobs/next', null, '{}', $worker));
            self::assertSame([$id, $attempt], [$job['id'], $job['attempt']], 'tried again at once');
            $this->request('POST', "/api/media-worker/jobs/$id/fail", null, ['reason' => 'ffmpeg : flux illisible'], $worker);
        }
        self::assertSame(204, $this->request('POST', '/api/media-worker/jobs/next', null, '{}', $worker)->getStatusCode(), 'given up after the third try');
        self::assertSame($before, $this->stored(), 'its place given back');
        $failed = $this->json($this->request('POST', "$this->base/course-files/$id/complete", $this->c->creator))['data'];
        self::assertSame(['failed', 'ffmpeg : flux illisible'], [$failed['status'], $failed['failure_reason']]);

        self::assertSame(204, $this->request('DELETE', "$this->base/course-files/$id", $this->c->creator)->getStatusCode());
        self::assertSame($before, $this->stored(), 'and not given back twice');
    }

    public function testADuplicatedCourseSharesItsFilesAndKeepsThemWhileOneShowsThem(): void
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Modèle']))['data'];
        $path = "$this->base/courses/{$course['id']}";
        $this->request('PATCH', $path, $this->c->creator, ['subtitle' => 'Pour tous', 'objectives' => ['Un', 'Deux'], 'level' => 'beginner', 'status' => null]);
        $upload = static fn(string $bytes): array => ['image' => new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, 'image')];
        $this->request('POST', "$path/image", $this->c->creator, [], [], $upload(CompanyLogoTest::image('png', 320, 180)));
        $first = $course['sections'][0]['id'];
        $second = $this->json($this->request('POST', "$path/sections", $this->c->creator, ['title' => 'Suite']))['data']['sections'][1]['id'];
        $pdf = $this->send('document', 'Procédure.pdf', self::PDF);
        $view = $this->json($this->request('POST', "$path/sections/$first/lessons", $this->c->creator, ['type' => 'document', 'file_id' => $pdf, 'downloadable' => true]))['data'];
        $lesson = $view['sections'][0]['lessons'][0]['id'];
        $zip = $this->send('attachment', 'Modèles.zip', "PK\x03\x04" . str_repeat("\x00", 40));
        $this->request('POST', "$path/lessons/$lesson/resources", $this->c->creator, ['file_id' => $zip]);
        $this->request('POST', "$path/sections/$second/lessons", $this->c->creator, ['type' => 'text', 'title' => 'À lire']);
        $this->request('PATCH', $path, $this->c->creator, ['status' => 'published']);
        $stored = $this->stored();

        $made = $this->request('POST', "$path/duplicate", $this->c->creator);
        self::assertSame(201, $made->getStatusCode(), (string) $made->getBody());
        $copy = $this->json($made)['data'];
        self::assertSame(
            ['Modèle (copie)', 'draft', 'Pour tous', ['Un', 'Deux'], 'beginner', true, ['Section 1', 'Suite'], 2],
            [$copy['title'], $copy['status'], $copy['subtitle'], $copy['objectives'], $copy['level'], $copy['has_image'], array_column($copy['sections'], 'title'), $copy['lessons_count']],
            'a draft, with its sheet, its image and its programme',
        );
        $copied = $copy['sections'][0]['lessons'][0];
        self::assertSame(['document', $pdf, true, ['Modèles.zip']], [$copied['type'], $copied['file']['id'], $copied['downloadable'], array_column(array_column($copied['resources'], 'file'), 'name')]);
        self::assertSame($stored, $this->stored(), 'the files are shared, counted once');

        // The original gone, the copy keeps its files; the copy gone, they leave.
        $this->request('PATCH', $path, $this->c->creator, ['status' => 'draft']);
        self::assertSame(204, $this->request('DELETE', $path, $this->c->creator)->getStatusCode());
        self::assertSame(self::PDF, (string) $this->request('GET', "$this->base/course-files/$pdf/content", $this->c->creator)->getBody());
        self::assertSame($stored, $this->stored());
        self::assertSame(204, $this->request('DELETE', "$this->base/courses/{$copy['id']}", $this->c->creator)->getStatusCode());
        self::assertSame(404, $this->request('GET', "$this->base/course-files/$pdf/content", $this->c->creator)->getStatusCode());
        self::assertSame($stored - strlen(self::PDF) - 44, $this->stored(), 'given back once, when the last lesson went');

        // A learner and another company copy nothing.
        $again = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'À nous']))['data']['id'];
        self::assertSame(403, $this->request('POST', "$this->base/courses/$again/duplicate", $this->c->learner)->getStatusCode());
        $other = $this->company('autre');
        self::assertSame(404, $this->request('POST', "/api/workspaces/{$other->id()}/courses/$again/duplicate", $other->creator)->getStatusCode());
    }

    public function testOrphanCourseFilesArePurgedAndGiveTheirStorageBack(): void
    {
        $before = $this->stored();
        $stale = (new \DateTimeImmutable('-' . (CourseFiles::ORPHAN_HOURS + 2) . ' hours'))->format('Y-m-d H:i:s');

        // 1. Abandoned incomplete upload (> 24h)
        $abandonedUpload = $this->json($this->request('POST', "$this->base/course-files", $this->c->creator, [
            'kind' => 'document', 'name' => 'Abandonne.pdf', 'size' => strlen(self::PDF),
        ]))['data']['id'];
        $this->connection()->executeStatement(
            'UPDATE course_file SET created_at = ?, updated_at = ? WHERE id = UNHEX(REPLACE(?, "-", ""))',
            [$stale, $stale, $abandonedUpload],
        );

        // 2. Abandoned ready file never attached to any lesson (> 24h)
        $abandonedReady = $this->send('document', 'Orphelin.pdf', self::PDF . '   ');
        $this->connection()->executeStatement(
            'UPDATE course_file SET created_at = ?, updated_at = ? WHERE id = UNHEX(REPLACE(?, "-", ""))',
            [$stale, $stale, $abandonedReady],
        );

        // 3. Abandoned failed video (> 24h): quota was already released when it failed, must not be released twice.
        $worker = ['Authorization' => 'Bearer ' . trim((string) ($_ENV['MEDIA_WORKER_TOKEN'] ?? getenv('MEDIA_WORKER_TOKEN')))];
        $abandonedFailed = $this->send('video', 'Casse.mp4', self::MP4);
        for ($i = 0; $i < 3; $i++) {
            $this->request('POST', '/api/media-worker/jobs/next', null, '{}', $worker);
            $this->request('POST', "/api/media-worker/jobs/$abandonedFailed/fail", null, ['reason' => 'corrompu'], $worker);
        }
        $this->connection()->executeStatement(
            'UPDATE course_file SET created_at = ?, updated_at = ? WHERE id = UNHEX(REPLACE(?, "-", ""))',
            [$stale, $stale, $abandonedFailed],
        );

        // 4. Fresh unattached file (< 24h): must be kept.
        $freshOrphan = $this->send('document', 'Recent.pdf', self::PDF);

        // 5 & 6. Old (> 24h) files attached to a lesson and a lesson resource: must both be kept.
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Gardés']))['data'];
        $coursePath = "$this->base/courses/{$course['id']}";
        $usedLessonFile = $this->send('document', 'Utilise.pdf', self::PDF . 'X');
        $lesson = $this->json($this->request('POST', "$coursePath/sections/{$course['sections'][0]['id']}/lessons", $this->c->creator, [
            'type' => 'document', 'file_id' => $usedLessonFile,
        ]))['data']['sections'][0]['lessons'][0]['id'];
        $usedResourceFile = $this->send('attachment', 'Joint.zip', "PK\x03\x04" . str_repeat("\x00", 40));
        $this->request('POST', "$coursePath/lessons/$lesson/resources", $this->c->creator, ['file_id' => $usedResourceFile]);
        foreach ([$usedLessonFile, $usedResourceFile] as $keptId) {
            $this->connection()->executeStatement(
                'UPDATE course_file SET created_at = ?, updated_at = ? WHERE id = UNHEX(REPLACE(?, "-", ""))',
                [$stale, $stale, $keptId],
            );
        }

        // Trigger through CourseFiles::purgeOrphans() (cross-workspace, just like cron.php).
        $this->entityManager()->clear();
        $removed = $this->service(CourseFiles::class)->purgeOrphans();
        self::assertSame(3, $removed, 'exact 3 stale unattached files purged');

        // Purged files are gone from DB & storage.
        foreach ([$abandonedUpload, $abandonedReady, $abandonedFailed] as $goneId) {
            self::assertSame(404, $this->request('GET', "$this->base/course-files/$goneId/content", $this->c->creator)->getStatusCode());
            self::assertSame(0, (int) $this->connection()->fetchOne(
                'SELECT COUNT(*) FROM course_file WHERE id = UNHEX(REPLACE(?, "-", ""))',
                [$goneId],
            ));
        }

        // Kept files are intact and readable.
        foreach ([$freshOrphan, $usedLessonFile, $usedResourceFile] as $keptId) {
            self::assertSame(200, $this->request('GET', "$this->base/course-files/$keptId/content", $this->c->creator)->getStatusCode());
        }

        // Storage quota matches ONLY the 3 kept files (no leak, no double-release on the failed video).
        $expectedStored = $before + strlen(self::PDF) + (strlen(self::PDF) + 1) + 44;
        self::assertSame($expectedStored, $this->stored());

        // CronEvent listener itself runs cleanly with zero errors.
        $this->service(\Cron\Infrastructure\Listeners\PurgeOrphanCourseFiles::class)(new \Cron\Domain\Events\CronEvent());
    }

    /**
     * A small file sent whole and made ready.
     *
     * @param array<string,mixed> $more
     */
    private function send(string $kind, string $name, string $bytes, array $more = []): string
    {
        $started = $this->request('POST', "$this->base/course-files", $this->c->creator, ['kind' => $kind, 'name' => $name, 'size' => strlen($bytes)] + $more);
        self::assertSame(201, $started->getStatusCode(), (string) $started->getBody());
        $id = $this->json($started)['data']['id'];
        $this->request('PUT', "$this->base/course-files/$id/parts/1", $this->c->creator, $bytes, ['Content-Type' => 'application/octet-stream']);
        $done = $this->request('POST', "$this->base/course-files/$id/complete", $this->c->creator);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());

        return $id;
    }

    private function stored(): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COALESCE(SUM(storage_bytes), 0) FROM workspace_usage WHERE workspace_id = ?',
            [$this->c->workspace->getId()->getValue()->getBytes()],
        );
    }
}
