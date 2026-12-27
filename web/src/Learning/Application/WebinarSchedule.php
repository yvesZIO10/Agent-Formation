<?php

declare(strict_types=1);

namespace Learning\Application;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Pure Webinar configuration & recurrence scheduler (Lot 2).
 *
 * Handles:
 * - Sanitizing `webinar_config_json` (`deck_pages`, `qa_duration_min`, `recurrence`).
 * - Computing upcoming fixed or weekly recurring occurrences in the webinar's timezone.
 * - Optional French public-holiday skipping (fixed + Easter-based movable feasts).
 */
final class WebinarSchedule
{
    public const MAX_DECK_PAGES = 60;

    /** Default real-time Raise-Hand floor control & anti-abuse guardrails for 1-to-N webinars. */
    public const DEFAULT_FLOOR_GUARDRAILS = [
        'hand_raise_enabled' => true,
        'approval_mode' => 'auto', // 'auto' | 'host_approval' | 'qa_only'
        'max_turn_sec' => 45,
        'cooldown_sec' => 90,
        'max_turns_per_attendee' => 3,
        'silence_cutoff_sec' => 12,
        'ai_moderation_enabled' => true,
        'broadcast_speaker_audio' => true,
    ];

    public static function scriptHash(string $script): string
    {
        return substr(hash('sha256', trim($script)), 0, 12);
    }

    /**
     * Normalizes `webinar_config_json` payloads from API or DB into a strict shape.
     *
     * @return array{
     *   deck_pages:list<array{page:int,title:string,extracted_text:string,speaker_script:string,duration_sec:int,audio_key?:?string,script_hash?:string}>,
     *   deck_version:int,
     *   qa_duration_min:int,
     *   recurrence:array{type:string,days:list<int>,time:string,skip_holidays:bool},
     *   floor_guardrails:array{hand_raise_enabled:bool,approval_mode:string,max_turn_sec:int,cooldown_sec:int,max_turns_per_attendee:int,silence_cutoff_sec:int,ai_moderation_enabled:bool,broadcast_speaker_audio:bool}
     * }
     */
    public static function cleanConfig(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        $cfg = is_array($raw) ? $raw : [];

        $pages = [];
        if (is_array($cfg['deck_pages'] ?? null)) {
            $seenPages = [];
            foreach ($cfg['deck_pages'] as $idx => $item) {
                if (!is_array($item)) {
                    continue;
                }
                $pageNum = isset($item['page']) && is_numeric($item['page']) ? (int) $item['page'] : ($idx + 1);
                $pageNum = max(1, min(self::MAX_DECK_PAGES, $pageNum));
                if (isset($seenPages[$pageNum])) {
                    continue;
                }
                $seenPages[$pageNum] = true;
                $title = mb_substr(trim((string) ($item['title'] ?? '')), 0, 180);
                if ($title === '') {
                    $title = "Slide {$pageNum}";
                }
                $extracted = mb_substr(trim((string) ($item['extracted_text'] ?? '')), 0, 4000);
                $script = mb_substr(trim((string) ($item['speaker_script'] ?? '')), 0, 4000);
                $dur = isset($item['duration_sec']) && is_numeric($item['duration_sec'])
                    ? max(10, min(600, (int) $item['duration_sec']))
                    : self::estimateDurationSec($script !== '' ? $script : $extracted);

                $entry = [
                    'page' => $pageNum,
                    'title' => $title,
                    'extracted_text' => $extracted,
                    'speaker_script' => $script,
                    'duration_sec' => $dur,
                ];
                if (is_string($item['audio_key'] ?? null) && trim($item['audio_key']) !== '') {
                    $entry['audio_key'] = mb_substr(trim($item['audio_key']), 0, 255);
                }
                // Of the script as the machine wrote it: once edited by hand it no longer matches, and the text is kept.
                if (is_string($item['script_hash'] ?? null) && preg_match('/\A[0-9a-f]{12}\z/', $item['script_hash']) === 1) {
                    $entry['script_hash'] = $item['script_hash'];
                }
                $pages[] = $entry;
                if (count($pages) >= self::MAX_DECK_PAGES) {
                    break;
                }
            }
            usort($pages, static fn(array $a, array $b): int => $a['page'] <=> $b['page']);
        }

        $qaDuration = isset($cfg['qa_duration_min']) && is_numeric($cfg['qa_duration_min'])
            ? max(0, min(30, (int) $cfg['qa_duration_min']))
            : 5;

        $rawRec = is_array($cfg['recurrence'] ?? null) ? $cfg['recurrence'] : [];
        $recType = strtolower(trim((string) ($rawRec['type'] ?? 'none')));
        if (!in_array($recType, ['none', 'weekly'], true)) {
            $recType = 'none';
        }
        $days = [];
        if (is_array($rawRec['days'] ?? null)) {
            foreach ($rawRec['days'] as $d) {
                if (is_numeric($d)) {
                    $di = (int) $d;
                    if ($di >= 1 && $di <= 7) {
                        $days[$di] = $di;
                    }
                }
            }
        }
        ksort($days);
        $daysList = array_values($days);
        if ($recType === 'weekly' && $daysList === []) {
            $daysList = [2, 4]; // Tuesday & Thursday sensible default
        }

        $timeRaw = trim((string) ($rawRec['time'] ?? '17:00'));
        if (preg_match('/\A([01]?\d|2[0-3]):([0-5]\d)\z/', $timeRaw, $m) === 1) {
            $time = sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        } else {
            $time = '17:00';
        }

        $rawGuard = is_array($cfg['floor_guardrails'] ?? null) ? $cfg['floor_guardrails'] : [];
        $approvalMode = strtolower(trim((string) ($rawGuard['approval_mode'] ?? self::DEFAULT_FLOOR_GUARDRAILS['approval_mode'])));
        if (!in_array($approvalMode, ['auto', 'host_approval', 'qa_only'], true)) {
            $approvalMode = self::DEFAULT_FLOOR_GUARDRAILS['approval_mode'];
        }
        $floorGuardrails = [
            'hand_raise_enabled' => array_key_exists('hand_raise_enabled', $rawGuard)
                ? (bool) $rawGuard['hand_raise_enabled']
                : self::DEFAULT_FLOOR_GUARDRAILS['hand_raise_enabled'],
            'approval_mode' => $approvalMode,
            'max_turn_sec' => isset($rawGuard['max_turn_sec']) && is_numeric($rawGuard['max_turn_sec'])
                ? max(15, min(120, (int) $rawGuard['max_turn_sec']))
                : self::DEFAULT_FLOOR_GUARDRAILS['max_turn_sec'],
            'cooldown_sec' => isset($rawGuard['cooldown_sec']) && is_numeric($rawGuard['cooldown_sec'])
                ? max(0, min(600, (int) $rawGuard['cooldown_sec']))
                : self::DEFAULT_FLOOR_GUARDRAILS['cooldown_sec'],
            'max_turns_per_attendee' => isset($rawGuard['max_turns_per_attendee']) && is_numeric($rawGuard['max_turns_per_attendee'])
                ? max(1, min(10, (int) $rawGuard['max_turns_per_attendee']))
                : self::DEFAULT_FLOOR_GUARDRAILS['max_turns_per_attendee'],
            'silence_cutoff_sec' => isset($rawGuard['silence_cutoff_sec']) && is_numeric($rawGuard['silence_cutoff_sec'])
                ? max(5, min(30, (int) $rawGuard['silence_cutoff_sec']))
                : self::DEFAULT_FLOOR_GUARDRAILS['silence_cutoff_sec'],
            'ai_moderation_enabled' => array_key_exists('ai_moderation_enabled', $rawGuard)
                ? (bool) $rawGuard['ai_moderation_enabled']
                : self::DEFAULT_FLOOR_GUARDRAILS['ai_moderation_enabled'],
            'broadcast_speaker_audio' => array_key_exists('broadcast_speaker_audio', $rawGuard)
                ? (bool) $rawGuard['broadcast_speaker_audio']
                : self::DEFAULT_FLOOR_GUARDRAILS['broadcast_speaker_audio'],
        ];

        return [
            'deck_pages' => $pages,
            // The published version of a presentation whose slides are shown, 0 for a PDF.
            'deck_version' => is_numeric($cfg['deck_version'] ?? null) ? max(0, (int) $cfg['deck_version']) : 0,
            'qa_duration_min' => $qaDuration,
            'recurrence' => [
                'type' => $recType,
                'days' => $daysList,
                'time' => $time,
                'skip_holidays' => !empty($rawRec['skip_holidays']),
            ],
            'floor_guardrails' => $floorGuardrails,
        ];
    }

    /** Estimates realistic spoken duration in seconds (~145 words/minute) for a slide script. */
    public static function estimateDurationSec(string $text): int
    {
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        $count = is_array($words) ? count($words) : 0;
        if ($count <= 0) {
            return 35;
        }

        return max(15, min(300, (int) round(($count / 145) * 60)));
    }

    /**
     * Computes upcoming scheduled occurrences for a webinar row (`fixed` single date or `weekly` recurrence).
     *
     * @param array<string,mixed> $row
     * @return list<array{starts_at:int,iso:string,local_label:string}>
     */
    public static function upcomingOccurrences(array $row, int $limit = 4, ?DateTimeImmutable $now = null): array
    {
        $scheduleMode = (string) ($row['schedule_mode'] ?? Webinars::SCHEDULE_EVERGREEN);
        if ($scheduleMode !== Webinars::SCHEDULE_FIXED) {
            return [];
        }

        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $tz = self::safeTimezone((string) ($row['timezone'] ?? 'Europe/Paris'));
        $cfg = self::cleanConfig($row['webinar_config_json'] ?? null);
        $rec = $cfg['recurrence'];
        $durationMin = max(5, (int) ($row['duration_min'] ?? 30));

        if ($rec['type'] === 'weekly' && $rec['days'] !== []) {
            [$hour, $minute] = array_map('intval', explode(':', $rec['time']));
            $localNow = $now->setTimezone($tz);
            // Allow joining an occurrence that started within the last duration window.
            $graceCutoff = $now->getTimestamp() - ($durationMin * 60);
            $results = [];
            $cursor = $localNow->setTime($hour, $minute, 0);

            for ($offset = 0; $offset < 120 && count($results) < max(1, min(12, $limit)); $offset++) {
                $candidate = $cursor->modify("+{$offset} days");
                $isoDow = (int) $candidate->format('N'); // 1=Mon .. 7=Sun
                if (!in_array($isoDow, $rec['days'], true)) {
                    continue;
                }
                if ($rec['skip_holidays'] && self::isFrenchPublicHoliday($candidate)) {
                    continue;
                }
                $utcTs = $candidate->getTimestamp();
                if ($utcTs < $graceCutoff) {
                    continue;
                }
                $results[] = [
                    'starts_at' => $utcTs,
                    'iso' => $candidate->setTimezone(new DateTimeZone('UTC'))->format(DateTimeImmutable::ATOM),
                    'local_label' => self::formatFrenchDate($candidate),
                ];
            }

            return $results;
        }

        $rawStarts = $row['starts_at'] ?? null;
        if (is_string($rawStarts) && trim($rawStarts) !== '') {
            try {
                $dt = new DateTimeImmutable($rawStarts, new DateTimeZone('UTC'));
                $local = $dt->setTimezone($tz);

                return [[
                    'starts_at' => $dt->getTimestamp(),
                    'iso' => $dt->format(DateTimeImmutable::ATOM),
                    'local_label' => self::formatFrenchDate($local),
                ]];
            } catch (Throwable) {
                return [];
            }
        }

        return [];
    }

    /**
     * Returns the effective next/current occurrence UTC timestamp for a webinar row, or null for evergreen.
     *
     * @param array<string,mixed> $row
     */
    public static function effectiveStartsAt(array $row, ?DateTimeImmutable $now = null): ?int
    {
        $list = self::upcomingOccurrences($row, 1, $now);
        if ($list !== []) {
            return $list[0]['starts_at'];
        }

        $rawStarts = $row['starts_at'] ?? null;
        if (is_string($rawStarts) && trim($rawStarts) !== '') {
            try {
                return (new DateTimeImmutable($rawStarts, new DateTimeZone('UTC')))->getTimestamp();
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    /** Checks fixed & Easter-based French public holidays (11 statutory holidays). */
    public static function isFrenchPublicHoliday(DateTimeImmutable $localDate): bool
    {
        $year = (int) $localDate->format('Y');
        $md = $localDate->format('m-d');
        $fixed = [
            '01-01', // Jour de l'an
            '05-01', // Fête du Travail
            '05-08', // Victoire 1945
            '07-14', // Fête nationale
            '08-15', // Assomption
            '11-01', // Toussaint
            '11-11', // Armistice 1918
            '12-25', // Noël
        ];
        if (in_array($md, $fixed, true)) {
            return true;
        }

        // Anonymous Gregorian algorithm for Easter Sunday (no ext-calendar needed).
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        $easter = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day), $localDate->getTimezone());
        $movable = [
            $easter->modify('+1 day')->format('m-d'),   // Lundi de Pâques
            $easter->modify('+39 days')->format('m-d'), // Ascension
            $easter->modify('+50 days')->format('m-d'), // Lundi de Pentecôte
        ];

        return in_array($md, $movable, true);
    }

    private static function safeTimezone(string $tz): DateTimeZone
    {
        try {
            return new DateTimeZone(trim($tz) !== '' ? trim($tz) : 'Europe/Paris');
        } catch (Throwable) {
            return new DateTimeZone('Europe/Paris');
        }
    }

    private static function formatFrenchDate(DateTimeImmutable $dt): string
    {
        $days = [1 => 'Lun.', 2 => 'Mar.', 3 => 'Mer.', 4 => 'Jeu.', 5 => 'Ven.', 6 => 'Sam.', 7 => 'Dim.'];
        $months = [
            1 => 'janv.', 2 => 'févr.', 3 => 'mars', 4 => 'avr.', 5 => 'mai', 6 => 'juin',
            7 => 'juil.', 8 => 'août', 9 => 'sept.', 10 => 'oct.', 11 => 'nov.', 12 => 'déc.',
        ];
        $dow = $days[(int) $dt->format('N')];
        $mon = $months[(int) $dt->format('n')];

        return sprintf('%s %d %s · %s', $dow, (int) $dt->format('j'), $mon, $dt->format('H\hi'));
    }
}
