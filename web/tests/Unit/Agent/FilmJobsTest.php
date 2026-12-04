<?php

declare(strict_types=1);

namespace Tests\Unit\Agent;

use Agent\Application\FilmJobs;
use PHPUnit\Framework\TestCase;

final class FilmJobsTest extends TestCase
{
    public function testCuesOfAnSrtStayInsideTheFilm(): void
    {
        $srt = "1\r\n00:00:01,000 --> 00:00:03,500\r\nBienvenue à <i>l'entrepôt</i>.\r\n\r\n"
            . "2\n00:00:04,000 --> 00:00:09,000\nRestez dans les allées\nmarquées au sol.\n\n"
            . "3\n00:00:09,500 --> 00:00:09,500\nvide\n\n"
            . "4\n00:01:00,000 --> 00:01:02,000\nhors du film\n";

        self::assertSame([
            [1000, 3500, "Bienvenue à l'entrepôt."],
            [4000, 8000, "Restez dans les allées\nmarquées au sol."],
        ], FilmJobs::cues($srt, 8000));
        self::assertSame([], FilmJobs::cues('', 8000));
    }
}
