<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Learning\Application\CourseFiles;

/** Course files uploaded then abandoned past CourseFiles::ORPHAN_HOURS leave storage and release their quota. */
final class PurgeOrphanCourseFiles
{
    public function __construct(private CourseFiles $files)
    {
    }

    public function __invoke(CronEvent $event): void
    {
        $this->files->purgeOrphans();
    }
}
