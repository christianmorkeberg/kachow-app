<?php

declare(strict_types=1);

namespace App\Support;

use App\Data\WorkLog;
use App\Data\WorkSchedule;
use DateTimeImmutable;
use DateTimeZone;

/**
 * What a period asks of each workplace, for the hours card's bar: the hours WORKED, the hours EXPECTED by today, and the hours PLANNED for the whole period (the one to
 * reach). A workplace with its own work schedule uses that (days off credit hours). One without gets its work days from the user's work calendar ("Arbejde"): a day with
 * an event whose job (first word of the title) is that workplace counts HOURS_PER_DAY. A workplace with neither has no plan — it cannot be behind.
 */
final class WorkPlan
{
    public const HOURS_PER_DAY = 7.5;
    /** Longest period a plan is made for (a month and a bit); a year is just hours. */
    public const MAX_DAYS = 70;

    /**
     * The local dates on which each workplace has a work event in the calendar.
     *
     * @param list<array<string, mixed>> $events calendar events (summary, start, end, allDay, calendar)
     * @param list<string> $places workplace labels (already grouped)
     * @param array<string, string> $groupMap from WorkPlaceGroups::map()
     *
     * @return array<string, list<string>> place → sorted dates
     */
    public static function workdays(array $events, array $places, string $calendarName, string $aliasesRaw = '', array $groupMap = []): array
    {
        $needle = mb_strtolower(trim($calendarName));
        $found  = [];
        foreach ($events as $e) {
            if ($needle !== '' && mb_strtolower((string) ($e['calendar'] ?? '')) !== $needle) {
                continue;
            }
            $job = WorkLog::jobFromTitle((string) ($e['summary'] ?? ''));
            if ($job === '') {
                continue;
            }
            $place = self::placeFor($job, $places, $aliasesRaw, $groupMap);
            if ($place === null) {
                continue;
            }
            foreach (self::daysOf($e) as $d) {
                $found[$place][$d] = true;
            }
        }
        $out = [];
        foreach ($found as $place => $days) {
            $dates = array_keys($days);
            sort($dates);
            $out[$place] = $dates;
        }

        return $out;
    }

    /** @param list<string> $places @param array<string, string> $groupMap */
    private static function placeFor(string $job, array $places, string $aliasesRaw, array $groupMap): ?string
    {
        $cands = array_unique(array_filter([
            mb_strtolower($job),
            mb_strtolower(WorkLog::expandJobAlias($job, $aliasesRaw)),
            mb_strtolower((string) WorkPlaceGroups::canon($groupMap, $job)),
        ]));
        foreach ($places as $p) {
            $pl = mb_strtolower($p);
            foreach ($cands as $c) {
                if ($pl === $c || str_starts_with($pl, $c . ' ')) {
                    return $p;
                }
            }
        }

        return null;
    }

    /** @param array<string, mixed> $e @return list<string> the local dates an event covers */
    private static function daysOf(array $e): array
    {
        $start = (string) ($e['start'] ?? '');
        if (strlen($start) < 10) {
            return [];
        }
        $first = substr($start, 0, 10);
        $last  = $first;
        $end   = (string) ($e['end'] ?? '');
        if (strlen($end) >= 10) {
            $lastD = new DateTimeImmutable(substr($end, 0, 10));
            if ((bool) ($e['allDay'] ?? false) || (strlen($end) >= 16 && substr($end, 11, 5) === '00:00')) {
                $lastD = $lastD->modify('-1 day');   // an all-day end is exclusive; a timed event ending at midnight belongs to the day before
            }
            $last = $lastD->format('Y-m-d');
        }
        $out = [];
        for ($d = new DateTimeImmutable($first), $n = 0; $d->format('Y-m-d') <= $last && $n < self::MAX_DAYS; $d = $d->modify('+1 day'), $n++) {
            $out[] = $d->format('Y-m-d');
        }

        return $out;
    }

    /**
     * The plan of a workplace WITHOUT a target, from calendar work days: planned = the days from tomorrow to the end of the period × HOURS_PER_DAY. Nothing to be behind on.
     *
     * @param array<string, list<string>> $daysByPlace from workdays()
     * @param array<string, int> $workedByPlace minutes worked in the period
     *
     * @return list<array<string, mixed>>
     */
    public static function fromCalendar(array $daysByPlace, array $workedByPlace, string $from, string $to, string $today, float $perDay = self::HOURS_PER_DAY): array
    {
        $out = [];
        foreach ($daysByPlace as $place => $dates) {
            $in = array_values(array_filter($dates, static fn (string $d): bool => $d >= $from && $d <= $to));
            if ($in === []) {
                continue;
            }
            $ahead = count(array_filter($in, static fn (string $d): bool => $d > $today));
            $out[] = self::entry($place, 'calendar', null, null, (int) ($workedByPlace[$place] ?? 0), 0, null, (int) round($ahead * $perDay * 60));
        }

        return $out;
    }

    /**
     * One workplace's line. `target` = what the period asks (a schedule; null without one); `worked` so far; `paidOff` = target hours of the days paid off; `planned` = hours
     * scheduled from tomorrow (null when unknown); `total` = worked + paid off + planned; `projected` = total − target (does the plan reach the target); `expected` = the
     * target up to today and `balance` = worked + paid off so far − expected (behind NOW).
     *
     * @return array<string, mixed>
     */
    public static function entry(string $place, string $source, ?int $target, ?int $expected, int $worked, int $credited, ?int $paidOff = null, ?int $planned = null): array
    {
        $balance   = $expected !== null ? $worked + $credited - $expected : null;
        $total     = $planned !== null ? $worked + (int) $paidOff + $planned : null;
        $projected = $target !== null && $total !== null ? $total - $target : null;

        return ['place' => $place, 'source' => $source, 'target' => $target, 'expected' => $expected, 'worked' => $worked, 'credited' => $credited, 'paid_off' => $paidOff,
            'planned' => $planned, 'total' => $total,
            'balance' => $balance, 'label' => $balance !== null ? WorkSchedule::signed($balance) : null,
            'projected' => $projected, 'projected_label' => $projected !== null ? WorkSchedule::signed($projected) : null];
    }

    /**
     * The plan of a period for the hours card: a workplace with a schedule has a target and is planned from the work calendar; one without is just worked and planned.
     * Never throws: a missing calendar connection or table just means fewer plan lines.
     *
     * @param list<string> $places candidate workplace labels (grouped)
     * @param array<string, int> $workedByPlace
     *
     * @return list<array<string, mixed>>
     */
    public static function build(\App\Data\WorkEvents $events, WorkSchedule $schedule, \App\Data\UserSettings $settings, int $userId, array $places, array $workedByPlace, string $from, string $to, string $today): array
    {
        $cal  = self::calendarEvents($settings, $userId, $from, $to);
        $days = [];
        if ($cal !== null) {
            $groupMap = WorkPlaceGroups::map((string) ($settings->get($userId, 'work_place_groups') ?? ''));
            $days     = self::workdays($cal, $places, (string) ($settings->get($userId, 'work_calendar') ?? WorkLog::WORK_CALENDAR), (string) ($settings->get($userId, 'job_aliases') ?? ''), $groupMap);
        }
        $out  = [];
        $left = [];
        foreach ($places as $p) {
            $r = null;
            try {
                $r = $schedule->rangePlan($userId, $p, $from, $to, $today, $cal !== null ? ($days[$p] ?? []) : null);
            } catch (\Throwable) {
                $r = null;
            }
            if ($r !== null) {
                $out[] = self::entry($p, 'schedule', $r['target'], $r['expected'], $r['worked'], $r['credited'], $r['paidOff'], $r['planned']);
            } else {
                $left[] = $p;
            }
        }
        if ($left !== []) {
            $out = array_merge($out, self::fromCalendar(array_intersect_key($days, array_flip($left)), $workedByPlace, $from, $to, $today));
        }

        return $out;
    }

    /**
     * The work calendar's events for the range, kept 15 minutes in a temp file (the open card re-reads every half minute). Null when there is no calendar to read.
     *
     * @return list<array<string, mixed>>|null
     */
    private static function calendarEvents(\App\Data\UserSettings $settings, int $userId, string $from, string $to): ?array
    {
        $name = (string) ($settings->get($userId, 'work_calendar') ?? WorkLog::WORK_CALENDAR);
        $file = sys_get_temp_dir() . '/kachow-workdays-' . md5($userId . '|' . $from . '|' . $to . '|' . $name) . '.json';
        if (is_file($file) && time() - (int) filemtime($file) < 900) {
            $c = json_decode((string) file_get_contents($file), true);
            if (is_array($c)) {
                return $c;
            }
        }
        try {
            $tz  = new DateTimeZone('Europe/Copenhagen');
            $cal = new \App\Data\Calendar(\App\Auth\GoogleOAuth::fromEnv(new \App\Data\Users()));
            $raw = $cal->getEvents($userId, (new DateTimeImmutable($from . ' 00:00:00', $tz))->format(DATE_RFC3339), (new DateTimeImmutable($to . ' 23:59:59', $tz))->format(DATE_RFC3339));
        } catch (\Throwable) {
            return null;
        }
        $needle = mb_strtolower(trim($name));
        $keep   = [];
        foreach ($raw as $e) {
            if ($needle === '' || mb_strtolower((string) ($e['calendar'] ?? '')) === $needle) {
                $keep[] = ['summary' => (string) ($e['summary'] ?? ''), 'start' => (string) ($e['start'] ?? ''), 'end' => (string) ($e['end'] ?? ''), 'allDay' => (bool) ($e['allDay'] ?? false), 'calendar' => (string) ($e['calendar'] ?? '')];
            }
        }
        @file_put_contents($file, json_encode($keep), LOCK_EX);

        return $keep;
    }
}
