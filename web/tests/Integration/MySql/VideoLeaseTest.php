<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Conversation\Application\VideoVisionJobs;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\VideoVisionJobEntity;
use Doctrine\DBAL\DriverManager;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;

final class VideoLeaseTest extends AgentTestCase
{
    public function testAWorkerOwnsAnUploadUntilDisconnectAndRepeatedInterruptionsTerminate(): void
    {
        $conversation = new ConversationEntity($this->c->workspace, $this->c->owner, 'Orion reprise');
        $file = new FileEntity($this->c->workspace, new Storage('test'), new ObjectKey('orion.mp4'), new Url(null), new Size(350));
        $attachment = new ConversationAttachmentEntity($conversation, $file, 'orion.mp4', 'video/mp4', 'video', 350);
        $job = new VideoVisionJobEntity($conversation, $attachment, $this->c->owner, 'training', 'openai', 'test');
        foreach ([$conversation, $file, $attachment, $job] as $row) {
            $this->em()->persist($row);
        }
        $this->em()->flush();
        $db = $this->connection();
        $id = (string) $job->getId();
        $jobs = $this->service(VideoVisionJobs::class);
        $db->executeStatement("UPDATE video_vision_job SET status='uploading', updated_at=NOW() - INTERVAL 90 SECOND, attempts=5 WHERE id=UUID_TO_BIN(?)", [$id]);
        $jobs->processById($id);
        $this->em()->refresh($job);
        self::assertSame(5, $job->getAttempts());
        $db->executeStatement("UPDATE video_vision_job SET updated_at=NOW() - INTERVAL 150 SECOND WHERE id=UUID_TO_BIN(?)", [$id]);
        $worker = DriverManager::getConnection($db->getParams());
        $key = "vision:$id";
        try {
            self::assertSame(1, (int) $worker->fetchOne('SELECT GET_LOCK(?, 0)', [$key]));
            $jobs->processById($id);
            $this->em()->refresh($job);
            self::assertSame('uploading', $job->getStatus());
            self::assertSame(5, $job->getAttempts());
        } finally {
            $worker->close();
        }
        // The client can return from close() before MySQL handles the end of its session.
        // The next cron pass must work on its first try once the server releases the lock.
        $deadline = hrtime(true) + 5_000_000_000;
        do {
            $free = (int) $db->fetchOne('SELECT IS_FREE_LOCK(?)', [$key]);
            if ($free === 1) {
                break;
            }
            usleep(20_000);
        } while (hrtime(true) < $deadline);
        self::assertSame(1, $free, 'MySQL did not release the disconnected worker’s lock');
        self::assertSame(1, $jobs->pollActiveJobs());
        $this->em()->refresh($job);
        self::assertSame('failed', $job->getStatus());
        self::assertSame(6, $job->getAttempts());
        self::assertSame(0, $jobs->pollActiveJobs(), 'An interrupted upload cannot keep retrying after the limit');
        self::assertSame(0.0, $job->toView()['credits_charged']);
        self::assertSame(1, (int) $db->fetchOne('SELECT IS_FREE_LOCK(?)', [$key]));
    }
}
