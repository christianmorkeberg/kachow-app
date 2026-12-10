<?php

declare(strict_types=1);

namespace App\Data;

use App\Database;
use App\Support\WorkPlaceGroups;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Append-only work-time punches (in/out) and the logic that derives sessions and
 * totals from them. An event log (rather than stored sessions) is deliberate:
 * geofence triggers double-fire and iOS "Leave" is often missed, so we keep raw
 * events and pair them at read time, which survives those glitches.
 *
 * occurred_at is stored in UTC; all day/week boundaries and display use the
 * local zone (Europe/Copenhagen).
 */
final class WorkEvents
{
    public const LOCAL_TZ = 'Europe/Copenhagen';

    /** A repeat of the same punch within this many minutes is treated as a bounce. */
    public const DEDUP_MINUTES = 5;

    /** work_events.source for punches the automatic location clock writes. */
    public const SOURCE_LOCATION = 'location';

    /** Selectable bucketings for the work-hours bar chart. */
    public const CHART_MODES = ['week', '4w', '12w', 'year'];

    /** An open session older than this (no clock-out) is a forgotten punch, not "ongoing". */
    private const STALE_OPEN_HOURS = 16;

    private PDO $db;
    /** @var array<int, array<string, string>> the user's workplace groups (lower-case label → group), read once per user */
    private array $placeMaps = [];

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::get();
    }

    /**
     * A workplace label as the user's groups see it: "DTU Risø" and "DTU Lyngby" are both "DTU" when the user said so (set_workplace_group). Everything that reads or filters
     * places goes through this, so one group is one workplace on the card, in balances, summaries and exports. Unchanged when no groups are set (or the setting cannot be read).
     */
    public function canon(int $userId, ?string $label): ?string
    {
        if ($label === null || trim($label) === '') {
            return $label;
        }
        if (!isset($this->placeMaps[$userId])) {
            try {
                $this->placeMaps[$userId] = WorkPlaceGroups::map((new UserSettings($this->db))->get($userId, 'work_place_groups') ?? '');
            } catch (\Throwable) {
                $this->placeMaps[$userId] = [];
            }
        }

        return WorkPlaceGroups::canon($this->placeMaps[$userId], $label);
    }

    /**
     * Records a punch. $occurredAtUtc defaults to now (UTC). De-dupes an identical
     * punch within DEDUP_MINUTES of the previous one.
     *
     * @return array{status:string, id?:int, kind:string, occurred_at:string, local:string}
     */
    public function add(
        int $userId,
        string $kind,
        ?string $occurredAtUtc = null,
        string $source = 'manual',
        ?string $note = null,
        ?string $location = null
    ): array {
        $kind = $kind === 'out' ? 'out' : 'in';
        $loc  = $location !== null ? mb_substr(trim($location), 0, 64) : null;
        if ($loc === '') {
            $loc = null;
        }
        $at   = $occurredAtUtc !== null && $occurredAtUtc !== ''
            ? (new DateTimeImmutable($occurredAtUtc))->setTimezone(new DateTimeZone('UTC'))
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $atStr = $at->format('Y-m-d H:i:s');

        // A bounce is the same punch (same kind AND same place) within the window;
        // a quick out-here / in-there across two workplaces is NOT a duplicate.
        $last = $this->lastEvent($userId);
        if ($last !== null && $last['kind'] === $kind
            && $this->locKey($last['location']) === $this->locKey($loc)) {
            $lastAt = new DateTimeImmutable($last['occurred_at'], new DateTimeZone('UTC'));
            if (abs($at->getTimestamp() - $lastAt->getTimestamp()) <= self::DEDUP_MINUTES * 60) {
                return [
                    'status'      => 'duplicate',
                    'kind'        => $kind,
                    'location'    => $loc,
                    'occurred_at' => $atStr,
                    'local'       => $this->toLocal($atStr)->format('H:i'),
                ];
            }
        }

        $stmt = $this->db->prepare(
            'INSERT INTO work_events (user_id, kind, occurred_at, location, source, note)
             VALUES (:u, :k, :at, :loc, :src, :note)'
        );
        $stmt->execute([':u' => $userId, ':k' => $kind, ':at' => $atStr, ':loc' => $loc, ':src' => $source, ':note' => $note]);

        return [
            'status'      => 'ok',
            'id'          => (int) $this->db->lastInsertId(),
            'kind'        => $kind,
            'location'    => $loc,
            'occurred_at' => $atStr,
            'local'       => $this->toLocal($atStr)->format('H:i'),
        ];
    }

    /**
     * Deletes one event by id, scoped to the user. Returns true if removed. Deleting a punch the
     * location clock made marks that day as fixed by hand, so the clock never puts it back.
     */
    public function delete(int $userId, int $eventId): bool
    {
        $src = $this->db->prepare('SELECT source, occurred_at FROM work_events WHERE id = :id AND user_id = :u');
        $src->execute([':id' => $eventId, ':u' => $userId]);
        $row = $src->fetch();
        if ($row !== false && (string) $row['source'] === self::SOURCE_LOCATION) {
            $this->markManualDay($userId, $this->toLocal((string) $row['occurred_at'])->format('Y-m-d'));
        }

        $stmt = $this->db->prepare('DELETE FROM work_events WHERE id = :id AND user_id = :u');
        $stmt->execute([':id' => $eventId, ':u' => $userId]);

        return $stmt->rowCount() > 0;
    }

    /** One punch with everything needed to put it back (source and note too). @return array{id:int, kind:string, occurred_at:string, location:?string, source:string, note:?string}|null */
    public function rawRow(int $userId, int $eventId): ?array
    {
        $st = $this->db->prepare('SELECT id, kind, occurred_at, location, source, note FROM work_events WHERE id = :id AND user_id = :u');
        $st->execute([':id' => $eventId, ':u' => $userId]);
        $r = $st->fetch();
        if ($r === false) {
            return null;
        }

        return [
            'id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'occurred_at' => (string) $r['occurred_at'],
            'location' => $r['location'] !== null ? (string) $r['location'] : null, 'source' => (string) $r['source'], 'note' => $r['note'] !== null ? (string) $r['note'] : null,
        ];
    }

    /** Puts a deleted punch back exactly as it was (a new id; the pairing is by time and place). Returns the new id. */
    public function insertRaw(int $userId, array $row): int
    {
        $this->db->prepare('INSERT INTO work_events (user_id, kind, occurred_at, location, source, note) VALUES (:u, :k, :at, :loc, :src, :note)')->execute([
            ':u' => $userId, ':k' => $row['kind'] === 'out' ? 'out' : 'in', ':at' => (string) $row['occurred_at'], ':loc' => $row['location'] ?? null,
            ':src' => (string) ($row['source'] ?? 'manual'), ':note' => $row['note'] ?? null,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** Sets one punch's workplace ('' / null = none). A punch the location clock made counts as fixed by hand for its day. */
    public function setLocation(int $userId, int $eventId, ?string $place): bool
    {
        $row = $this->rawRow($userId, $eventId);
        if ($row === null) {
            return false;
        }
        $loc = $place !== null ? mb_substr(trim($place), 0, 64) : null;
        $loc = $loc === '' ? null : $loc;
        if ($row['source'] === self::SOURCE_LOCATION) {
            $this->markManualDay($userId, $this->toLocal($row['occurred_at'])->format('Y-m-d'));
        }
        $st = $this->db->prepare('UPDATE work_events SET location = :l WHERE id = :id AND user_id = :u');
        $st->execute([':l' => $loc, ':id' => $eventId, ':u' => $userId]);

        return true;
    }

    /**
     * Moves a whole session (its clock-in and clock-out) to another workplace — "that was DTU Risø" — for the card's tap-to-assign.
     * Returns the change-log rows (the punches as they were) or null when the session isn't this user's.
     *
     * @return list<array<string,mixed>>|null
     */
    public function setSessionPlace(int $userId, int $inId, ?int $outId, ?string $place): ?array
    {
        $s = $this->sessionOf($userId, $inId);
        if ($s === null || ($outId !== null && $s['out_id'] !== $outId)) {
            return null;
        }
        $before = [];
        foreach ([$s['in_id'], $s['out_id']] as $id) {
            if ($id === null) {
                continue;
            }
            $r = $this->rawRow($userId, (int) $id);
            if ($r !== null) {
                $before[] = $r;
                $this->setLocation($userId, (int) $id, $place);
            }
        }

        return $before;
    }

    /** Moves one punch to another UTC time (a correction, not a new punch). A punch the location clock made counts as fixed by hand for its day. */
    public function moveEvent(int $userId, int $eventId, string $newUtc): bool
    {
        $row = $this->rawRow($userId, $eventId);
        if ($row === null) {
            return false;
        }
        if ($row['source'] === self::SOURCE_LOCATION) {
            $this->markManualDay($userId, $this->toLocal($row['occurred_at'])->format('Y-m-d'));
        }
        $st = $this->db->prepare('UPDATE work_events SET occurred_at = :at WHERE id = :id AND user_id = :u');
        $st->execute([':at' => $newUtc, ':id' => $eventId, ':u' => $userId]);

        return true;
    }

    /**
     * When a clock-out at $atUtc for this place would have no open session to close: the session that already ended before it (the last punch of that place
     * before $atUtc is an 'out'), else null. A stray out is never counted, so the caller refuses it and points at the existing session.
     *
     * @return array{in_id:int, out_id:?int, place:?string, day:string, date:string, in:string, out:?string, minutes:?int}|null
     */
    public function closedSessionBefore(int $userId, ?string $place, string $atUtc): ?array
    {
        $at     = new DateTimeImmutable($atUtc, new DateTimeZone('UTC'));
        $events = $this->eventsBetween($userId, gmdate('Y-m-d H:i:s', $at->getTimestamp() - (self::STALE_OPEN_HOURS + 8) * 3600), gmdate('Y-m-d H:i:s', $at->getTimestamp()));
        $key    = $this->locKey($this->canon($userId, $place));
        $last   = null;
        foreach ($events as $e) {
            if ($this->locKey($e['location']) === $key || $key === '') {
                $last = $e;
            }
        }
        if ($last === null || $last['kind'] !== 'out') {
            return null;
        }

        return $this->sessionOf($userId, $last['id']);
    }

    /** Removes a punch the location clock itself made (its own correction — not a manual edit). */
    public function removeLocationEvent(int $userId, int $eventId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM work_events WHERE id = :id AND user_id = :u AND source = :s');
        $stmt->execute([':id' => $eventId, ':u' => $userId, ':s' => self::SOURCE_LOCATION]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Every punch in [fromUtc, toUtc) with where it came from (for the location clock).
     *
     * @return list<array{id:int, kind:string, occurred_at:string, location:?string, source:string}>
     */
    public function eventsWithSource(int $userId, string $fromUtc, string $toUtc): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, kind, occurred_at, location, source, note FROM work_events
             WHERE user_id = :u AND occurred_at >= :from AND occurred_at < :to
             ORDER BY occurred_at ASC, id ASC'
        );
        $stmt->execute([':u' => $userId, ':from' => $fromUtc, ':to' => $toUtc]);

        return array_map(static fn (array $r): array => [
            'id'          => (int) $r['id'],
            'kind'        => (string) $r['kind'],
            'occurred_at' => (string) $r['occurred_at'],
            'location'    => $r['location'] !== null ? (string) $r['location'] : null,
            'source'      => (string) $r['source'],
        ], $stmt->fetchAll());
    }

    /** Records that the user fixed this local day by hand (location clock keeps out). */
    public function markManualDay(int $userId, string $localDate): void
    {
        try {
            $chk = $this->db->prepare('SELECT 1 FROM work_clock_manual_days WHERE user_id = :u AND day = :d');
            $chk->execute([':u' => $userId, ':d' => $localDate]);
            if ($chk->fetchColumn() === false) {
                $this->db->prepare('INSERT INTO work_clock_manual_days (user_id, day) VALUES (:u, :d)')
                    ->execute([':u' => $userId, ':d' => $localDate]);
            }
        } catch (\Throwable $e) {
            error_log('work_clock_manual_days: ' . $e->getMessage());   // table missing before the migration
        }
    }

    /** Whether the user marked this local day as fixed by hand (see markManualDay). */
    public function isManualDay(int $userId, string $localDate): bool
    {
        try {
            $chk = $this->db->prepare('SELECT 1 FROM work_clock_manual_days WHERE user_id = :u AND day = :d');
            $chk->execute([':u' => $userId, ':d' => $localDate]);

            return $chk->fetchColumn() !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * One event by id, scoped to the user, with its LOCAL date (for re-showing that day).
     *
     * @return array{id:int, kind:string, occurred_at:string, location:?string, local_date:string}|null
     */
    public function find(int $userId, int $eventId): ?array
    {
        $stmt = $this->db->prepare('SELECT id, kind, occurred_at, location FROM work_events WHERE id = :id AND user_id = :u');
        $stmt->execute([':id' => $eventId, ':u' => $userId]);
        $r = $stmt->fetch();
        if ($r === false) {
            return null;
        }

        return [
            'id'          => (int) $r['id'],
            'kind'        => (string) $r['kind'],
            'occurred_at' => (string) $r['occurred_at'],
            'location'    => $r['location'] !== null ? (string) $r['location'] : null,
            'local_date'  => $this->toLocal((string) $r['occurred_at'])->format('Y-m-d'),
        ];
    }

    /**
     * The derived session an event belongs to (as its clock-in or clock-out), so deleting a
     * wrong session removes BOTH punches: dropping only the 'in' leaves a stray 'out' behind,
     * and dropping only the 'out' would turn the session into an open/forgotten one.
     * Null when the event isn't part of a session (a stray or duplicate punch).
     *
     * @return array{in_id:int, out_id:?int, place:?string, day:string, date:string, in:string, out:?string, minutes:?int}|null
     */
    public function sessionOf(int $userId, int $eventId): ?array
    {
        $ev = $this->find($userId, $eventId);
        if ($ev === null) {
            return null;
        }
        $at   = new DateTimeImmutable($ev['occurred_at'], new DateTimeZone('UTC'));
        $span = (self::STALE_OPEN_HOURS + 8) * 3600;
        $events = $this->eventsBetween(
            $userId,
            gmdate('Y-m-d H:i:s', $at->getTimestamp() - $span),
            gmdate('Y-m-d H:i:s', $at->getTimestamp() + $span)
        );
        foreach ($this->pairByLocation($events) as $s) {
            if ($s['in_id'] !== $eventId && $s['out_id'] !== $eventId) {
                continue;
            }
            $in  = $this->toLocal($s['in']);
            $out = $s['out'] !== null ? $this->toLocal($s['out']) : null;

            return [
                'in_id'   => $s['in_id'],
                'out_id'  => $s['out_id'],
                'place'   => $s['location'],
                'day'     => $in->format('D j M'),
                'date'    => $in->format('Y-m-d'),
                'in'      => $in->format('H:i'),
                'out'     => $out?->format('H:i'),
                'minutes' => $out !== null ? (int) round(($out->getTimestamp() - $in->getTimestamp()) / 60) : null,
            ];
        }

        return null;
    }

    /** @return array{id:int, kind:string, occurred_at:string, location:?string}|null */
    public function lastEvent(int $userId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, kind, occurred_at, location FROM work_events WHERE user_id = :u ORDER BY occurred_at DESC, id DESC LIMIT 1'
        );
        $stmt->execute([':u' => $userId]);
        $r = $stmt->fetch();
        if ($r === false) {
            return null;
        }

        return [
            'id'          => (int) $r['id'],
            'kind'        => (string) $r['kind'],
            'occurred_at' => (string) $r['occurred_at'],
            'location'    => $r['location'] !== null ? (string) $r['location'] : null,
        ];
    }

    /**
     * Whether the user is currently clocked in (last event is an 'in' recent enough
     * to be a live session, not a forgotten punch).
     */
    public function isClockedIn(int $userId): bool
    {
        $last = $this->lastEvent($userId);
        if ($last === null || $last['kind'] !== 'in') {
            return false;
        }
        $inAt = new DateTimeImmutable($last['occurred_at'], new DateTimeZone('UTC'));

        return (time() - $inAt->getTimestamp()) <= self::STALE_OPEN_HOURS * 3600;
    }

    /**
     * The user's currently-open sessions (latest event per workplace is an 'in').
     *
     * @return array<int, array{place:?string, in_id:int, occurred_at:string}>
     */
    public function openSessions(int $userId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, kind, location, occurred_at FROM work_events
             WHERE user_id = :u AND occurred_at >= :since
             ORDER BY occurred_at ASC, id ASC'
        );
        $stmt->execute([':u' => $userId, ':since' => gmdate('Y-m-d H:i:s', time() - 60 * 86400)]);   // computed here, so it is not MySQL-only SQL

        $latest = [];
        foreach ($stmt->fetchAll() as $r) {
            $latest[(string) ($r['location'] ?? '')] = $r;
        }

        $out = [];
        foreach ($latest as $r) {
            if ((string) $r['kind'] === 'in') {
                $out[] = [
                    'place'       => $r['location'] !== null ? (string) $r['location'] : null,
                    'in_id'       => (int) $r['id'],
                    'occurred_at' => (string) $r['occurred_at'],
                ];
            }
        }

        return $out;
    }

    /**
     * Currently-open sessions (per user + workplace) that haven't been nudged yet —
     * i.e. the latest event for that (user, place) is an 'in' with no clock-out and
     * nudged_at still NULL. The cron decides which of these are worth a reminder.
     *
     * @return array<int, array{id:int, user_id:int, location:?string, occurred_at:string}>
     */
    public function openSessionsForNudge(): array
    {
        // Single scan over recent events, grouped in PHP (the table stays small for
        // a personal app, and this avoids a self-join). The latest event per
        // (user, place) that is an un-nudged 'in' is an open session to consider.
        // Bounded to 60 days so the scan can't grow unbounded; an open session
        // older than that is a stale forgotten punch handled via the hours card.
        $rows = $this->db->query(
            "SELECT id, user_id, kind, location, occurred_at, nudged_at
             FROM work_events
             WHERE occurred_at >= (NOW() - INTERVAL 60 DAY)
             ORDER BY user_id ASC, occurred_at ASC, id ASC"
        )->fetchAll();

        $latest = [];
        foreach ($rows as $r) {
            $key          = $r['user_id'] . '|' . (string) ($r['location'] ?? '');
            $latest[$key] = $r; // ascending order → last write per group is the latest event
        }

        $out = [];
        foreach ($latest as $r) {
            if ((string) $r['kind'] === 'in' && $r['nudged_at'] === null) {
                $out[] = [
                    'id'          => (int) $r['id'],
                    'user_id'     => (int) $r['user_id'],
                    'location'    => $r['location'] !== null ? (string) $r['location'] : null,
                    'occurred_at' => (string) $r['occurred_at'],
                ];
            }
        }

        return $out;
    }

    /**
     * Marks an open session's clock-in as nudged, atomically. Returns true only if
     * this call is the one that claimed it (so the reminder fires exactly once even
     * if two cron runs overlap).
     */
    public function claimNudge(int $inEventId): bool
    {
        $stmt = $this->db->prepare('UPDATE work_events SET nudged_at = NOW() WHERE id = :id AND nudged_at IS NULL');
        $stmt->execute([':id' => $inEventId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Summarises worked time over a scope ('today' | 'yesterday' | 'week' |
     * 'lastweek' | 'month' | 'lastmonth'), an explicit local date (YYYY-MM-DD), or an
     * inclusive local date RANGE ($date … $toDate). Returns totals, the sessions
     * overlapping the range, any forgotten clock-outs to fix, and a renderable card.
     *
     * @return array{
     *   scope:string, range_label:string, total_minutes:int, total_label:string,
     *   ongoing:bool, sessions:array<int,array<string,mixed>>,
     *   needs_fix:array<int,array<string,mixed>>, card:array<string,mixed>
     * }
     */
    public function summary(int $userId, string $scope = 'today', ?string $date = null, ?string $place = null, ?string $toDate = null): array
    {
        $tz  = new DateTimeZone(self::LOCAL_TZ);
        $utc = new DateTimeZone('UTC');
        [$startLocal, $endLocal, $rangeLabel, $scopeLabel] = $this->rangeFor($scope, $date, $tz, $toDate);

        $fromUtc = $startLocal->setTimezone($utc);
        $toUtc   = $endLocal->setTimezone($utc);
        // Widen the query back a little to catch an 'in' that started before the range.
        $queryFrom = $fromUtc->modify('-18 hours');

        $events   = $this->eventsBetween($userId, $queryFrom->format('Y-m-d H:i:s'), $toUtc->format('Y-m-d H:i:s'));
        $sessions = $this->pairByLocation($events); // pairs per workplace, tags each session with its place

        $filterKey = ($place !== null && trim($place) !== '') ? $this->locKey($this->canon($userId, $place)) : null;

        $nowUtc          = new DateTimeImmutable('now', $utc);
        $totalMinutes    = 0;
        $ongoing         = false;
        $displaySessions = [];
        $needsFix        = [];
        $perLoc          = []; // locKey => ['place'=>label, 'minutes'=>int]

        foreach ($sessions as $s) {
            if ($filterKey !== null && !$this->placeMatches($s['location'], $filterKey)) {
                continue;
            }
            $in  = new DateTimeImmutable($s['in'], $utc);
            $out = $s['out'] !== null ? new DateTimeImmutable($s['out'], $utc) : null;

            $end       = $out;
            $isOngoing = false;
            if ($out === null) {
                if (($nowUtc->getTimestamp() - $in->getTimestamp()) <= self::STALE_OPEN_HOURS * 3600) {
                    $end       = $nowUtc; // live session, still on the clock
                    $isOngoing = true;
                } else {
                    // Forgotten clock-out — surface it, don't count it.
                    if ($in >= $fromUtc && $in < $toUtc) {
                        $needsFix[] = [
                            'in_id' => $s['in_id'],
                            'place' => $s['location'],
                            'day'   => $this->toLocal($s['in'])->format('D j M'),
                            'in'    => $this->toLocal($s['in'])->format('H:i'),
                        ];
                    }
                    continue;
                }
            }

            // Overlap of [in, end] with the range → the minutes that count.
            $ovStart  = max($in->getTimestamp(), $fromUtc->getTimestamp());
            $ovEnd    = min($end->getTimestamp(), $toUtc->getTimestamp());
            $inRange  = $ovEnd > $ovStart ? (int) round(($ovEnd - $ovStart) / 60) : 0;
            $totalMinutes += $inRange;
            if ($inRange > 0) {
                $k = $this->locKey($s['location']);
                $perLoc[$k] ??= ['place' => $s['location'], 'minutes' => 0];
                $perLoc[$k]['minutes'] += $inRange;
            }

            // Show sessions that started within the range.
            if ($in >= $fromUtc && $in < $toUtc) {
                $mins = (int) round((($end->getTimestamp()) - $in->getTimestamp()) / 60);
                $displaySessions[] = [
                    'in_id'    => $s['in_id'],
                    'out_id'   => $s['out_id'],
                    // Who made the punches: 'location' (the automatic work clock), 'assistant' (chat / voice), or another source
                    // (a Shortcut …). The only honest answer to "how did this get here?".
                    'in_source'  => $s['in_source'] ?? null,
                    'out_source' => $s['out_source'] ?? null,
                    'in_note'    => $s['in_note'] ?? null,   // e.g. "Working from home"
                    'place'    => $s['location'],
                    'day'      => $this->toLocal($s['in'])->format('D j M'),
                    'date'     => $this->toLocal($s['in'])->format('Y-m-d'),
                    'in'       => $this->toLocal($s['in'])->format('H:i'),
                    'out'      => $out !== null ? $this->toLocal($s['out'])->format('H:i') : null,
                    'ongoing'  => $isOngoing,
                    'minutes'  => $mins,
                    'duration' => self::fmtDuration($mins),
                ];
                $ongoing = $ongoing || $isOngoing;
            }
        }

        // Per-workplace breakdown (only meaningful when >1 labelled place appears).
        $places = [];
        foreach ($perLoc as $row) {
            $places[] = ['place' => $row['place'], 'total' => self::fmtDuration($row['minutes']), 'minutes' => $row['minutes']];
        }
        usort($places, static fn (array $a, array $b): int => $b['minutes'] <=> $a['minutes']);
        $labelledCount = count(array_filter($places, static fn (array $p): bool => trim((string) $p['place']) !== ''));
        $multiPlace    = $labelledCount > 1;

        $totalLabel = self::fmtDuration($totalMinutes);
        $card = [
            'kind'        => 'work_hours',
            // The exact view, so an open card can be re-requested (live refresh while clocked in).
            'query'       => ['scope' => $scope, 'date' => $date, 'to' => $toDate, 'place' => $filterKey !== null ? $place : null],
            'title'       => $scopeLabel . ($filterKey !== null ? ' · ' . $place : ''),
            'range'       => $rangeLabel,
            // First and last local day of the range, so the card can draw one bar per day (empty days included).
            'from'        => $startLocal->format('Y-m-d'),
            'to'          => $endLocal->modify('-1 day')->format('Y-m-d'),
            'total'       => $totalLabel,
            'total_minutes' => $totalMinutes,
            'ongoing'     => $ongoing,
            // Where the user is on the clock right now (whatever period is shown): the card's Clock in / Clock out button reads it.
            'clock'       => ['open' => array_map(fn (array $o): array => ['place' => $o['place'], 'since' => $this->toLocal($o['occurred_at'])->format('H:i')], $this->openSessions($userId))],
            'multi_place' => $multiPlace,
            'places'      => $multiPlace
                ? array_map(static fn (array $p): array => ['place' => $p['place'], 'total' => $p['total'], 'minutes' => $p['minutes']], $places)
                : [],
            'sessions'    => array_map(static fn (array $s): array => [
                'in_id'    => $s['in_id'],
                'out_id'   => $s['out_id'],
                'day'      => $s['day'],
                'date'     => $s['date'],
                'place'    => $s['place'],
                'in'       => $s['in'],
                'out'      => $s['out'],
                'ongoing'  => $s['ongoing'],
                'duration' => $s['duration'],
                'minutes'  => $s['minutes'],
            ], $displaySessions),
            'needs_fix'   => array_map(static fn (array $f): array => [
                'day' => $f['day'], 'in' => $f['in'], 'place' => $f['place'],
            ], $needsFix),
            'known_places' => $this->knownPlaces($userId),   // what the card offers when a session's workplace is set by tapping it
        ];

        return [
            'scope'         => $scope,
            'range_label'   => $rangeLabel,
            'total_minutes' => $totalMinutes,
            'total_label'   => $totalLabel,
            'ongoing'       => $ongoing,
            'sessions'      => $displaySessions,
            'needs_fix'     => $needsFix,
            'places'        => $places,
            'card'          => $card,
        ];
    }

    /** The periods the hours card's toggle offers; 'today' is the single-day view, the rest are chart presets. */
    public const OVERVIEW_PERIODS = ['today', 'week', '4w', '12w', 'year'];

    /** Sessions a card carries for the whole range; a bigger range carries only its latest bar's, the rest load on tap. */
    private const OVERVIEW_MAX_SESSIONS = 60;

    /**
     * ONE card for hours (it used to be two: a sessions card and a bar chart): the range's total, one bar per
     * day/week/month when the range spans several days, and the session lines — which the page narrows to the
     * bar you tap. Built from the same pieces as before (summary() for totals and sessions, breakdown() for
     * the bars), so the numbers agree with what each used to say.
     *
     * $req: period ('today'|'week'|'4w'|'12w'|'year'), or scope/date/to (the get_work_hours way), plus place and
     * bucket ('day'|'week'|'month', custom ranges only). The normalised request is kept in `query`, so the page
     * can refresh exactly this view.
     *
     * @param array<string, mixed> $req
     * @return array<string, mixed> a `work_hours` card
     */
    public function overview(int $userId, array $req): array
    {
        $tz     = new DateTimeZone(self::LOCAL_TZ);
        $period = isset($req['period']) && in_array($req['period'], self::OVERVIEW_PERIODS, true) ? (string) $req['period'] : null;
        $place  = isset($req['place']) && trim((string) $req['place']) !== '' ? trim((string) $req['place']) : null;
        $bucket = isset($req['bucket']) && in_array($req['bucket'], ['day', 'week', 'month'], true) ? (string) $req['bucket'] : null;
        $scope  = (string) ($req['scope'] ?? 'today');
        $date   = self::isoDateOrNull($req['date'] ?? null);
        $toDate = self::isoDateOrNull($req['to'] ?? null);

        // 1) The days the card covers.
        if ($period === 'today') {
            $scope = 'today';
            $date  = $toDate = null;
        }
        if ($period !== null && $period !== 'today') {
            [$bs, $title, $label] = $this->chartBuckets($period, $tz);
            $from = $bs[0]['start'];
            $to   = $bs[count($bs) - 1]['end']->modify('-1 day');
            $mode = $period;
        } else {
            [$start, $endEx, $label, $title] = $this->rangeFor($scope, $date, $tz, $toDate);
            $from = $start;
            $to   = $endEx->modify('-1 day');
            $mode = $date === null && $scope === 'today' ? 'today' : ($date === null && $scope === 'week' ? 'week' : null);
        }
        if ($this->daysBetweenLocal($from, $to) > 400) {
            $from = $to->modify('-400 days');   // the same cap the bars use, so totals and bars agree
        }
        $fromIso = $from->format('Y-m-d');
        $toIso   = $to->format('Y-m-d');
        $multi   = $fromIso !== $toIso;

        // 2) Totals + session lines for exactly those days.
        $sum  = $this->summary($userId, 'today', $fromIso, $place, $toIso);
        $card = $sum['card'];
        $card['title'] = $title;
        $card['range'] = $label;
        $card['from']  = $fromIso;
        $card['to']    = $toIso;
        $card['mode']  = $mode;
        $card['query'] = ['period' => $period, 'scope' => $period === null ? $scope : null, 'date' => $date, 'to' => $toDate,
            'place' => $place, 'bucket' => $bucket];

        // 3) Bars, when there is more than a day to compare.
        if ($multi) {
            $chart = $period !== null && $period !== 'today'
                ? $this->breakdown($userId, $period, null, null, null, $place)
                : $this->breakdown($userId, 'week', $fromIso, $toIso, $bucket, $place);
            $card['bars']        = $chart['bars'];
            $card['bucket_word'] = $chart['bucket_word'];
            $card['avg']         = $chart['avg'];
            $card['stacked']     = $chart['stacked'];
            if ($chart['stacked']) {
                // The bars' per-place split follows THIS order, so the legend must too.
                $card['multi_place'] = true;
                $card['places']      = array_map(static fn (array $p): array => [
                    'place' => $p['place'], 'total' => $p['total'], 'minutes' => $p['minutes'],
                ], $chart['places_all']);
            }
        }

        // 4) A range with a lot of sessions carries only its latest bar's; the rest load when a bar is tapped.
        $scopeFrom = $fromIso;
        $scopeTo   = $toIso;
        if ($multi && count($card['sessions']) > self::OVERVIEW_MAX_SESSIONS) {
            $latest = null;
            foreach (array_reverse($card['bars']) as $bar) {
                if ($bar['minutes'] > 0) {
                    $latest = $bar;
                    break;
                }
            }
            if ($latest !== null) {
                $card['sessions'] = $this->summary($userId, 'today', $latest['from'], $place, $latest['to'])['card']['sessions'];
                $scopeFrom = $latest['from'];
                $scopeTo   = $latest['to'];
            }
        }
        $card['sessions_scope'] = ['from' => $scopeFrom, 'to' => $scopeTo];

        // The schedule side of the range: per scope the range's worked / days-off / target / balance, the running balance, and the same per bar — so the card can
        // show a real overview (week, month, year) and not just hours.
        try {
            $ws = new WorkSchedule($this->db, $this);
            $scopes = [];
            foreach ($ws->balances($userId, null, $place) as $sc) {
                $days = $ws->dayTable($userId, $fromIso, $toIso, $sc['place'], $sc['place'] === null);
                $sum  = static function (string $f, string $t) use ($days): array {
                    $x = ['worked' => 0, 'credited' => 0, 'target' => 0];
                    foreach ($days as $d => $v) {
                        if ($d >= $f && $d <= $t) {
                            $x['worked'] += $v['worked']; $x['credited'] += $v['credited']; $x['target'] += $v['target'];
                        }
                    }

                    return $x + ['balance' => $x['worked'] + $x['credited'] - $x['target']];
                };
                $scopes[] = ['place' => $sc['place'], 'range' => $sum($fromIso, $toIso), 'running' => ['balance' => $sc['balance']['totals']['balance'], 'since' => $sc['balance']['from']], 'sum' => $sum];
            }
            if ($scopes !== []) {
                if (isset($card['bars'])) {
                    foreach ($card['bars'] as $i => $bar) {
                        if (isset($bar['from'], $bar['to'])) {
                            $card['bars'][$i]['sch'] = array_map(static fn (array $s): array => $s['sum']($bar['from'], $bar['to']), $scopes);
                        }
                    }
                }
                $card['schedule'] = ['scopes' => array_map(static fn (array $s): array => ['place' => $s['place'], 'range' => $s['range'], 'running' => $s['running']], $scopes)];
            }
        } catch (\Throwable) {
            // not migrated yet: the card is just hours
        }

        // Ahead / behind the work schedule (only when one is set up; never breaks the card).
        try {
            // One line per schedule scope (each workplace that has a schedule; the combined one): never summed, work at a place without a schedule is in none of them.
            $lines = [];
            $wsb   = new WorkSchedule($this->db, $this);
            $todayIso = \App\Support\LocalTime::today();
            foreach ($wsb->balances($userId, null, $place) as $sc) {
                $line = ['place' => $sc['place'], 'minutes' => $sc['balance']['totals']['balance'], 'label' => WorkSchedule::signed($sc['balance']['totals']['balance']), 'since' => $sc['balance']['from'], 'today' => $sc['balance']['today']];
                // This period's own balance (week / month / year): the days of the range that are already counted — from the schedule's start (nothing before it) up to and including
                // today (never the days still to come) — worked + days off − target. Not for a single day (that is the "today" part above).
                $pf = max($fromIso, $sc['balance']['from']);
                $pt = min($toIso, $todayIso);
                if ($fromIso !== $toIso && $pf <= $pt) {
                    $x = ['worked' => 0, 'credited' => 0, 'target' => 0];
                    foreach ($wsb->dayTable($userId, $pf, $pt, $sc['place'], $sc['place'] === null) as $v) {
                        $x['worked'] += $v['worked']; $x['credited'] += $v['credited']; $x['target'] += $v['target'];
                    }
                    $pb = $x['worked'] + $x['credited'] - $x['target'];
                    $line['period'] = ['minutes' => $pb, 'label' => WorkSchedule::signed($pb), 'from' => $pf, 'to' => $pt];
                }
                $lines[] = $line;
            }
            if ($lines !== []) {
                $card['balances'] = $lines;
            }
        } catch (\Throwable) {
            // not migrated yet / a hiccup: the card simply has no balance line
        }

        // What the period asks of each workplace (the card's bar: worked, expected by today, planned): a workplace's own schedule, else the work calendar at 7.5 h a day.
        // Only for a span of days up to ~2 months; never breaks the card.
        if ($multi && $this->daysBetweenLocal($from, $to) <= \App\Support\WorkPlan::MAX_DAYS) {
            try {
                $worked = [];
                foreach ($card['places'] ?? [] as $p) {
                    if (trim((string) $p['place']) !== '') {
                        $worked[(string) $p['place']] = (int) $p['minutes'];
                    }
                }
                if ($worked === []) {
                    $labels = array_values(array_unique(array_filter(array_map(static fn (array $x): string => trim((string) ($x['place'] ?? '')), $card['sessions'] ?? []))));
                    if (count($labels) === 1) {
                        $worked[$labels[0]] = (int) ($card['total_minutes'] ?? 0);
                    }
                }
                $cands = $place !== null ? [(string) $this->canon($userId, $place)] : array_values(array_unique(array_merge(array_keys($worked), $this->knownPlaces($userId))));
                $plan  = \App\Support\WorkPlan::build($this, new WorkSchedule($this->db, $this), new UserSettings($this->db), $userId, $cands, $worked, $fromIso, $toIso, \App\Support\LocalTime::today());
                if ($plan !== []) {
                    $card['plan'] = $plan;
                }
            } catch (\Throwable) {
                // no plan: the card is just hours
            }
        }

        return $card;
    }

    private static function isoDateOrNull(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? $v : null;
    }

    /**
     * Worked minutes per LOCAL day over [from, to] (inclusive, 'Y-m-d'): a session is split at local midnights; forgotten clock-outs are skipped; a live session counts
     * up to now. Optionally only one workplace.
     *
     * @return array<string, int> date => minutes (only days with work)
     */
    public function minutesPerDay(int $userId, string $from, string $to, ?string $place = null): array
    {
        $tz  = new DateTimeZone(self::LOCAL_TZ);
        $utc = new DateTimeZone('UTC');
        $fromLocal = new DateTimeImmutable($from . ' 00:00:00', $tz);
        $toLocal   = (new DateTimeImmutable($to . ' 00:00:00', $tz))->modify('+1 day');
        $events    = $this->eventsBetween($userId, $fromLocal->modify('-18 hours')->setTimezone($utc)->format('Y-m-d H:i:s'), $toLocal->setTimezone($utc)->format('Y-m-d H:i:s'));
        $filterKey = ($place !== null && trim($place) !== '') ? $this->locKey($this->canon($userId, $place)) : null;
        $now       = new DateTimeImmutable('now', $utc);
        $days      = [];
        foreach ($this->pairByLocation($events) as $s) {
            if ($filterKey !== null && !$this->placeMatches($s['location'], $filterKey)) {
                continue;
            }
            $in  = new DateTimeImmutable($s['in'], $utc);
            $end = $s['out'] !== null ? new DateTimeImmutable($s['out'], $utc) : null;
            if ($end === null) {
                if (($now->getTimestamp() - $in->getTimestamp()) > self::STALE_OPEN_HOURS * 3600) {
                    continue;
                }
                $end = $now;
            }
            $cursor = $in->setTimezone($tz)->setTime(0, 0);
            while ($cursor->getTimestamp() < $end->getTimestamp()) {
                $next = $cursor->modify('+1 day');
                $a = max($in->getTimestamp(), $cursor->getTimestamp(), $fromLocal->getTimestamp());
                $b = min($end->getTimestamp(), $next->getTimestamp(), $toLocal->getTimestamp());
                if ($b > $a) {
                    $k = $cursor->format('Y-m-d');
                    $days[$k] = ($days[$k] ?? 0) + (int) round(($b - $a) / 60);
                }
                $cursor = $next;
            }
        }
        ksort($days);

        return $days;
    }

    /**
     * Buckets worked minutes over a longer span for the bar chart: daily bars for the
     * current week, weekly bars for 4w/12w, or monthly bars for a year. A session's
     * minutes are split across whichever buckets it overlaps (so a shift crossing a
     * boundary is counted correctly); forgotten clock-outs are skipped, a live session
     * counts up to now. Returns the renderable card payload directly.
     *
     * @return array<string, mixed>
     */
    public function breakdown(
        int $userId,
        string $mode = 'week',
        ?string $from = null,
        ?string $to = null,
        ?string $bucket = null,
        ?string $place = null,
    ): array {
        $tz  = new DateTimeZone(self::LOCAL_TZ);
        $utc = new DateTimeZone('UTC');

        // A custom range ("1 Sep – today", "this year by month") — report #23: the chart only
        // knew four fixed periods, so anything else was "not possible".
        if ($from !== null && $from !== '' && $to !== null && $to !== '') {
            $mode = 'custom';
            [$buckets, $title, $rangeLabel, $bucketWord] = $this->customBuckets($from, $to, $bucket, $tz);
        } else {
            $mode = in_array($mode, self::CHART_MODES, true) ? $mode : 'week';
            [$buckets, $title, $rangeLabel, $bucketWord] = $this->chartBuckets($mode, $tz);
        }
        $filterKey = ($place !== null && trim($place) !== '') ? $this->locKey($this->canon($userId, $place)) : null;
        if ($filterKey !== null) {
            $title .= ' · ' . trim((string) $place);
        }

        $spanStart = $buckets[0]['start']->setTimezone($utc);
        $spanEnd   = $buckets[count($buckets) - 1]['end']->setTimezone($utc);
        $queryFrom = $spanStart->modify('-18 hours');

        $events   = $this->eventsBetween($userId, $queryFrom->format('Y-m-d H:i:s'), $spanEnd->format('Y-m-d H:i:s'));
        $sessions = $this->pairByLocation($events);
        $nowUtc   = new DateTimeImmutable('now', $utc);

        // Precompute each bucket's UTC window once.
        foreach ($buckets as $i => $b) {
            $buckets[$i]['minutes'] = 0;
            $buckets[$i]['byLoc']   = [];
            $buckets[$i]['ongoing'] = false;
            $buckets[$i]['from_ts'] = $b['start']->setTimezone($utc)->getTimestamp();
            $buckets[$i]['to_ts']   = $b['end']->setTimezone($utc)->getTimestamp();
        }

        $perLoc       = [];
        $totalMinutes = 0;

        foreach ($sessions as $s) {
            if ($filterKey !== null && !$this->placeMatches($s['location'], $filterKey)) {
                continue;
            }
            $in  = new DateTimeImmutable($s['in'], $utc);
            $out = $s['out'] !== null ? new DateTimeImmutable($s['out'], $utc) : null;

            $end       = $out;
            $isOngoing = false;
            if ($out === null) {
                if (($nowUtc->getTimestamp() - $in->getTimestamp()) <= self::STALE_OPEN_HOURS * 3600) {
                    $end       = $nowUtc;
                    $isOngoing = true;
                } else {
                    continue; // forgotten clock-out — don't count
                }
            }

            $inTs  = $in->getTimestamp();
            $endTs = $end->getTimestamp();
            foreach ($buckets as $i => $b) {
                $ovStart = max($inTs, $b['from_ts']);
                $ovEnd   = min($endTs, $b['to_ts']);
                if ($ovEnd <= $ovStart) {
                    continue;
                }
                $mins = (int) round(($ovEnd - $ovStart) / 60);
                if ($mins <= 0) {
                    continue;
                }
                $buckets[$i]['minutes'] += $mins;
                $totalMinutes           += $mins;
                if ($isOngoing && $endTs > $b['from_ts'] && $endTs <= $b['to_ts']) {
                    $buckets[$i]['ongoing'] = true;
                }
                $k          = $this->locKey($s['location']);
                $perLoc[$k] ??= ['place' => $s['location'], 'minutes' => 0];
                $perLoc[$k]['minutes'] += $mins;
                $buckets[$i]['byLoc'][$k] = ($buckets[$i]['byLoc'][$k] ?? 0) + $mins;
            }
        }

        $places = [];
        foreach ($perLoc as $row) {
            if ($row['minutes'] > 0) {
                $places[] = ['place' => $row['place'], 'total' => self::fmtDuration($row['minutes']), 'minutes' => $row['minutes']];
            }
        }
        usort($places, static fn (array $a, array $b): int => $b['minutes'] <=> $a['minutes']);
        $labelled   = array_filter($places, static fn (array $p): bool => trim((string) $p['place']) !== '');
        $multiPlace = count($labelled) > 1;

        // Bars; with several workplaces each bar also carries its per-place split (in the
        // order of `places`) so the card can stack them — "office vs client per week" at a glance.
        $placeKeys = array_map(fn (array $p): string => $this->locKey($p['place']), $places);
        $bars = array_map(static function (array $b) use ($multiPlace, $placeKeys): array {
            $bar = [
                'label'   => $b['label'],
                'sub'     => $b['sub'],
                // The local days this bar covers (inclusive) — the merged hours card narrows its session list to them.
                'from'    => $b['start']->format('Y-m-d'),
                'to'      => $b['end']->modify('-1 day')->format('Y-m-d'),
                'minutes' => $b['minutes'],
                'total'   => self::fmtDuration($b['minutes']),
                'ongoing' => $b['ongoing'],
            ];
            if ($multiPlace) {
                $bar['split'] = array_map(static fn (string $k): int => (int) ($b['byLoc'][$k] ?? 0), $placeKeys);
            }

            return $bar;
        }, $buckets);

        $active  = count(array_filter($buckets, static fn (array $b): bool => $b['minutes'] > 0));
        $avgMin  = $active > 0 ? (int) round($totalMinutes / $active) : 0;

        return [
            'kind'          => 'work_chart',
            'mode'          => $mode,
            'modes'         => [
                ['key' => 'week', 'label' => 'Week'],
                ['key' => '4w',   'label' => '4 wks'],
                ['key' => '12w',  'label' => '12 wks'],
                ['key' => 'year', 'label' => 'Year'],
            ],
            'title'         => $title,
            'range'         => $rangeLabel,
            'unit'          => 'h',
            'bucket_word'   => $bucketWord,
            'bars'          => $bars,
            'total'         => self::fmtDuration($totalMinutes),
            'total_minutes' => $totalMinutes,
            'avg'           => self::fmtDuration($avgMin),
            'places'        => $multiPlace
                ? array_map(static fn (array $p): array => ['place' => $p['place'], 'total' => $p['total']], $places)
                : [],
            'places_all'    => $places, // incl. minutes, for the model
            'stacked'       => $multiPlace,
            'filter'        => ['from' => $mode === 'custom' ? $from : null, 'to' => $mode === 'custom' ? $to : null,
                'bucket' => $mode === 'custom' ? $bucketWord : null, 'place' => $filterKey !== null ? trim((string) $place) : null],
            'has_data'      => $totalMinutes > 0,
        ];
    }

    /**
     * Buckets for a custom inclusive local date range. $bucket 'day'|'week'|'month', or
     * auto: ≤ 31 days → days, ≤ ~26 weeks → weeks, else months. Capped at 400 days / 60 bars.
     *
     * @return array{0: array<int, array{start:DateTimeImmutable, end:DateTimeImmutable, label:string, sub:string}>, 1:string, 2:string, 3:string}
     */
    private function customBuckets(string $from, string $to, ?string $bucket, DateTimeZone $tz): array
    {
        $a = (new DateTimeImmutable($from, $tz))->setTime(0, 0);
        $b = (new DateTimeImmutable($to, $tz))->setTime(0, 0);
        if ($b < $a) {
            [$a, $b] = [$b, $a];
        }
        if ($this->daysBetweenLocal($a, $b) > 400) {
            $a = $b->modify('-400 days');
        }
        $endEx = $b->modify('+1 day');
        $days  = $this->daysBetweenLocal($a, $endEx);

        if (!in_array($bucket, ['day', 'week', 'month'], true)) {
            $bucket = $days <= 31 ? 'day' : ($days <= 183 ? 'week' : 'month');
        }
        if ($bucket === 'day' && $days > 60) {
            $bucket = 'week';
        }

        $buckets = [];
        if ($bucket === 'day') {
            for ($d = $a; $d < $endEx; $d = $d->modify('+1 day')) {
                $buckets[] = ['start' => $d, 'end' => $d->modify('+1 day'), 'label' => $d->format($days <= 7 ? 'D' : 'j'), 'sub' => $d->format('D j M')];
            }
        } elseif ($bucket === 'week') {
            $dow = (int) $a->format('N');
            for ($w = $a->modify('-' . ($dow - 1) . ' days'); $w < $endEx; $w = $w->modify('+7 days')) {
                $buckets[] = ['start' => max($w, $a), 'end' => min($w->modify('+7 days'), $endEx), 'label' => 'W' . $w->format('W'), 'sub' => $w->format('j M')];
            }
        } else {
            for ($m = $a->modify('first day of this month'); $m < $endEx; $m = $m->modify('+1 month')) {
                $buckets[] = ['start' => max($m, $a), 'end' => min($m->modify('+1 month'), $endEx), 'label' => $m->format('M'), 'sub' => $m->format('Y')];
            }
        }

        $range = $a->format('j M') . ' – ' . $b->format($a->format('Y') === $b->format('Y') ? 'j M' : 'j M Y');

        return [$buckets, $range, $range, $bucket];
    }

    private function daysBetweenLocal(DateTimeImmutable $a, DateTimeImmutable $b): int
    {
        return (int) round(($b->getTimestamp() - $a->getTimestamp()) / 86400);
    }

    /**
     * Builds the ordered list of chart buckets (each with local start/end + labels)
     * plus the card title, range label and the word for one bucket ("day"/"week"/"month").
     *
     * @return array{0: array<int, array{start:DateTimeImmutable, end:DateTimeImmutable, label:string, sub:string}>, 1:string, 2:string, 3:string}
     */
    private function chartBuckets(string $mode, DateTimeZone $tz): array
    {
        $now     = new DateTimeImmutable('now', $tz);
        $buckets = [];

        if ($mode === 'week') {
            $dow = (int) $now->format('N');
            $mon = $now->setTime(0, 0)->modify('-' . ($dow - 1) . ' days');
            for ($i = 0; $i < 7; $i++) {
                $start     = $mon->modify("+{$i} days");
                $buckets[] = ['start' => $start, 'end' => $start->modify('+1 day'), 'label' => $start->format('D'), 'sub' => $start->format('j M')];
            }
            $range = $mon->format('j M') . ' – ' . $mon->modify('+6 days')->format('j M');
            return [$buckets, 'This week', $range, 'day'];
        }

        if ($mode === '4w' || $mode === '12w') {
            $n       = $mode === '4w' ? 4 : 12;
            $dow     = (int) $now->format('N');
            $thisMon = $now->setTime(0, 0)->modify('-' . ($dow - 1) . ' days');
            for ($i = $n - 1; $i >= 0; $i--) {
                $start     = $thisMon->modify("-{$i} weeks");
                $buckets[] = ['start' => $start, 'end' => $start->modify('+7 days'), 'label' => 'W' . $start->format('W'), 'sub' => $start->format('j M')];
            }
            $range = $buckets[0]['start']->format('j M') . ' – ' . $buckets[$n - 1]['end']->modify('-1 day')->format('j M');
            return [$buckets, "Last {$n} weeks", $range, 'week'];
        }

        // year — 12 calendar months ending with the current one.
        $first = $now->modify('first day of this month')->setTime(0, 0);
        for ($i = 11; $i >= 0; $i--) {
            $start     = $first->modify("-{$i} months");
            $buckets[] = ['start' => $start, 'end' => $start->modify('+1 month'), 'label' => $start->format('M'), 'sub' => $start->format('Y')];
        }
        $range = $buckets[0]['start']->format('M Y') . ' – ' . $buckets[11]['start']->format('M Y');
        return [$buckets, 'Last 12 months', $range, 'month'];
    }

    /**
     * Groups events per workplace and pairs each group into sessions, so a
     * clock-out at one place doesn't close an open session at another. Each session
     * is tagged with its place label (null if unlabelled).
     *
     * @param array<int,array{id:int,kind:string,occurred_at:string,location:?string}> $events ordered asc
     * @return array<int,array{in:string, out:?string, in_id:int, out_id:?int, location:?string}>
     */
    private function pairByLocation(array $events): array
    {
        $groups = [];
        foreach ($events as $e) {
            $groups[$this->locKey($e['location'] ?? null)][] = $e;
        }

        $sessions = [];
        foreach ($groups as $groupEvents) {
            $label = null;
            foreach ($groupEvents as $ge) {
                if (trim((string) ($ge['location'] ?? '')) !== '') {
                    $label = (string) $ge['location'];
                    break;
                }
            }
            foreach ($this->pair($groupEvents) as $sess) {
                $sess['location'] = $label;
                $sessions[]       = $sess;
            }
        }

        usort($sessions, static fn (array $a, array $b): int => strcmp($a['in'], $b['in']));

        return $sessions;
    }

    private function locKey(?string $s): string
    {
        return mb_strtolower(trim((string) $s));
    }

    /**
     * Whether a session's place label matches a place filter. Exact, or the label starts with
     * the filter as a whole word — so "Office" covers "Office", "Office North" and "Office South"
     * (report #23: asking for one employer found nothing because each site has its own label).
     * A more specific filter ("Office North") never matches the broader label ("Office").
     */
    private function placeMatches(?string $location, string $filterKey): bool
    {
        $loc = $this->locKey($location);
        if ($loc === $filterKey) {
            return true;
        }

        return $filterKey !== '' && str_starts_with($loc, $filterKey)
            && preg_match('/^[\s\-·,\/(]/u', mb_substr($loc, mb_strlen($filterKey))) === 1;
    }

    /**
     * The distinct workplace labels used in the last ~year — returned to the model when a
     * place filter matched nothing, so it can retry with a real label instead of giving up.
     *
     * @return list<string>
     */
    public function knownPlaces(int $userId): array
    {
        $stmt = $this->db->prepare(
            'SELECT DISTINCT location FROM work_events
             WHERE user_id = :u AND location IS NOT NULL AND location <> \'\' AND occurred_at >= :from'
        );
        $stmt->execute([':u' => $userId, ':from' => gmdate('Y-m-d H:i:s', time() - 400 * 86400)]);

        return array_values(array_unique(array_map(fn ($l): string => (string) $this->canon($userId, (string) $l), $stmt->fetchAll(PDO::FETCH_COLUMN))));
    }

    /**
     * Pairs a time-ordered (single-workplace) event list into sessions. Rule: the
     * first 'in' opens a session; a following 'out' closes it; extra 'in's while
     * open and extra 'out's while closed are ignored (dedup/misfire tolerance). A
     * trailing open 'in' is returned with out=null.
     *
     * @param array<int,array{id:int,kind:string,occurred_at:string}> $events ordered asc
     * @return array<int,array{in:string, out:?string, in_id:int, out_id:?int}>
     */
    private function pair(array $events): array
    {
        $sessions = [];
        $openIn   = null;
        foreach ($events as $e) {
            if ($e['kind'] === 'in') {
                if ($openIn === null) {
                    $openIn = $e;
                }
                // else: already open → ignore duplicate/re-entry
            } else { // out
                if ($openIn !== null) {
                    $sessions[] = [
                        'in'     => $openIn['occurred_at'],
                        'out'    => $e['occurred_at'],
                        'in_id'  => $openIn['id'],
                        'out_id' => $e['id'],
                        'in_source'  => $openIn['source'] ?? null,
                        'out_source' => $e['source'] ?? null,
                        'in_note'    => $openIn['note'] ?? null,
                    ];
                    $openIn = null;
                }
                // else: stray out → ignore
            }
        }
        if ($openIn !== null) {
            $sessions[] = ['in' => $openIn['occurred_at'], 'out' => null, 'in_id' => $openIn['id'], 'out_id' => null, 'in_source' => $openIn['source'] ?? null, 'out_source' => null, 'in_note' => $openIn['note'] ?? null];
        }

        return $sessions;
    }

    /**
     * @return array<int,array{id:int, kind:string, occurred_at:string, location:?string}>
     */
    private function eventsBetween(int $userId, string $fromUtc, string $toUtc): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, kind, occurred_at, location, source, note FROM work_events
             WHERE user_id = :u AND occurred_at >= :from AND occurred_at < :to
             ORDER BY occurred_at ASC, id ASC'
        );
        $stmt->execute([':u' => $userId, ':from' => $fromUtc, ':to' => $toUtc]);

        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[] = [
                'id'          => (int) $r['id'],
                'kind'        => (string) $r['kind'],
                'occurred_at' => (string) $r['occurred_at'],
                'location'    => $r['location'] !== null ? $this->canon($userId, (string) $r['location']) : null,
            ];
        }

        return $out;
    }

    /**
     * @return array{0:DateTimeImmutable,1:DateTimeImmutable,2:string,3:string}
     *         [startLocal, endLocal, rangeLabel, scopeLabel]
     */
    private function rangeFor(string $scope, ?string $date, DateTimeZone $tz, ?string $toDate = null): array
    {
        $now = new DateTimeImmutable('now', $tz);

        // Inclusive local date range, e.g. "1 Sep to today" (report #21: without it the
        // model probed single days and silently missed some).
        if ($date !== null && $date !== '' && $toDate !== null && $toDate !== '' && $toDate !== $date) {
            $a = (new DateTimeImmutable($date, $tz))->setTime(0, 0);
            $b = (new DateTimeImmutable($toDate, $tz))->setTime(0, 0);
            if ($b < $a) {
                [$a, $b] = [$b, $a];
            }
            $label = $a->format('j M') . ' – ' . $b->format($a->format('Y') === $b->format('Y') ? 'j M' : 'j M Y');
            if ($a->format('j') === '1' && $a->format('Y-m') === $b->format('Y-m') && $b->format('j') === $b->format('t')) {
                $label = $a->format('F Y');   // a whole calendar month reads as "November 2026"
            }
            return [$a, $b->modify('+1 day'), $label, $label];
        }

        if ($date !== null && $date !== '') {
            $d = (new DateTimeImmutable($date, $tz))->setTime(0, 0);
            return [$d, $d->modify('+1 day'), $d->format('D j M'), $d->format('D j M')];
        }

        if ($scope === 'week' || $scope === 'lastweek') {
            $dow     = (int) $now->format('N'); // 1 = Mon
            $thisMon = $now->setTime(0, 0)->modify('-' . ($dow - 1) . ' days');
            $start   = $scope === 'lastweek' ? $thisMon->modify('-7 days') : $thisMon;
            $end     = $start->modify('+7 days');
            $label   = $scope === 'lastweek' ? 'Last week' : 'This week';
            return [$start, $end, $start->format('j M') . ' – ' . $end->modify('-1 day')->format('j M'), $label];
        }

        if ($scope === 'month' || $scope === 'lastmonth') {
            $start = $now->setTime(0, 0)->modify('first day of this month');
            if ($scope === 'lastmonth') {
                $start = $start->modify('-1 month');
            }
            $end = $start->modify('+1 month');
            return [$start, $end, $start->format('F Y'), $scope === 'lastmonth' ? 'Last month' : 'This month'];
        }

        if ($scope === 'yesterday') {
            $start = $now->setTime(0, 0)->modify('-1 day');
            return [$start, $start->modify('+1 day'), $start->format('D j M'), 'Yesterday'];
        }

        $start = $now->setTime(0, 0); // today
        return [$start, $start->modify('+1 day'), $start->format('D j M'), 'Today'];
    }

    private function toLocal(string $utcDateTime): DateTimeImmutable
    {
        return (new DateTimeImmutable($utcDateTime, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::LOCAL_TZ));
    }

    private static function fmtDuration(int $minutes): string
    {
        $minutes = max(0, $minutes);
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        if ($h === 0) {
            return $m . 'm';
        }

        return $m === 0 ? $h . 'h' : $h . 'h ' . $m . 'm';
    }
}
