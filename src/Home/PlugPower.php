<?php

declare(strict_types=1);

namespace App\Home;

use App\Database;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Power use of the user's Shelly smart plugs: the readings the plugs' scripts post (api/plug-hook.php), the names the user gave them, and the usage
 * (kWh, and the cost when hourly prices are known) per plug over today / the week / the month. The tables may not exist yet (migration not run): every call then
 * answers "not set up" instead of failing.
 */
final class PlugPower
{
    public const TZ = 'Europe/Copenhagen';
    /** Longest gap (seconds) a power reading is assumed to hold for when integrating watts. */
    private const MAX_GAP = 900;
    /** A steady plug keeps one history row per this many seconds. */
    private const KEEP_EVERY = 55;

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::get();
    }

    public function available(): bool
    {
        try {
            $this->db->query('SELECT 1 FROM plug_readings LIMIT 1');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function validPlug(string $plug): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{3,40}$/', $plug) === 1;
    }

    /** Stores one reading. @return array{ok:bool, error?:string} */
    public function record(int $userId, string $plug, float $watts, ?float $totalWh, ?bool $on, ?float $voltage, ?int $atTs = null): array
    {
        if (!self::validPlug($plug)) {
            return ['ok' => false, 'error' => 'bad plug id'];
        }
        if ($watts < 0 || $watts > 6000) {
            return ['ok' => false, 'error' => 'implausible watts'];
        }
        if ($on !== null) {
            $this->confirmSwitch($userId, $plug, $on);
        }
        $ts = $atTs !== null && $atTs > 1_000_000_000 && $atTs <= time() + 300 ? $atTs : time();
        try {
            // The plug reports every ~10 s so the card can be live; the history keeps a row only when the power moved (more than 5 W / 5 %), the plug was switched,
            // or a minute has passed since the last kept one. kWh come from the plug's own counter, so nothing is lost by not keeping every report.
            $last = $this->db->prepare('SELECT recorded_at, watts, is_on FROM plug_readings WHERE user_id = :u AND plug = :p ORDER BY recorded_at DESC LIMIT 1');
            $last->execute([':u' => $userId, ':p' => $plug]);
            $prev = $last->fetch();
            if ($prev !== false) {
                $age  = $ts - (new DateTimeImmutable((string) $prev['recorded_at'], new DateTimeZone('UTC')))->getTimestamp();
                $pw   = (float) $prev['watts'];
                $same = $on === null || $prev['is_on'] === null || (bool) $prev['is_on'] === $on;
                if ($age >= 0 && $age < self::KEEP_EVERY && $same && abs($watts - $pw) <= max(5.0, 0.05 * $pw)) {
                    return ['ok' => true, 'kept' => false];
                }
            }

            $this->db->prepare('INSERT INTO plug_readings (user_id, plug, recorded_at, watts, total_wh, is_on, voltage) VALUES (:u, :p, :t, :w, :wh, :on, :v)')->execute([
                ':u' => $userId, ':p' => $plug, ':t' => gmdate('Y-m-d H:i:s', $ts), ':w' => round($watts, 2), ':wh' => $totalWh,
                ':on' => $on === null ? null : (int) $on, ':v' => $voltage,
            ]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'not set up yet (run the plug_power migration)'];
        }

        return ['ok' => true];
    }

    /** A switch command stops being handed to the plug after this many seconds (the plug was off the network; do not surprise anyone later). */
    private const COMMAND_TTL = 600;

    /** Asks a plug to switch: it is picked up by the plug's next check (every second, api/plug-cmd.php). Older unfinished commands for it are dropped. Null when the table is missing. */
    public function requestSwitch(int $userId, string $plug, bool $on): ?int
    {
        if (!self::validPlug($plug)) {
            return null;
        }
        try {
            $this->db->prepare('UPDATE plug_commands SET done_at = :n WHERE user_id = :u AND plug = :p AND done_at IS NULL')->execute([':n' => gmdate('Y-m-d H:i:s'), ':u' => $userId, ':p' => $plug]);
            $this->db->prepare('INSERT INTO plug_commands (user_id, plug, want_on, created_at) VALUES (:u, :p, :w, :n)')->execute([':u' => $userId, ':p' => $plug, ':w' => $on ? 1 : 0, ':n' => gmdate('Y-m-d H:i:s')]);

            return (int) $this->db->lastInsertId();
        } catch (\Throwable) {
            return null;
        }
    }

    /** The state a plug should be switched to now (the newest unfinished command, at most 10 minutes old), or null. */
    public function pendingSwitch(int $userId, string $plug): ?bool
    {
        try {
            $st = $this->db->prepare(
                'SELECT want_on FROM plug_commands WHERE user_id = :u AND plug = :p AND done_at IS NULL AND created_at >= :since ORDER BY id DESC LIMIT 1'
            );
            $st->execute([':u' => $userId, ':p' => $plug, ':since' => gmdate('Y-m-d H:i:s', time() - self::COMMAND_TTL)]);
            $v = $st->fetchColumn();

            return $v === false ? null : (bool) (int) $v;
        } catch (\Throwable) {
            return null;
        }
    }

    /** True once the plug has reported the state the command asked for. */
    public function switchDone(int $userId, int $commandId): bool
    {
        try {
            $st = $this->db->prepare('SELECT done_at FROM plug_commands WHERE id = :id AND user_id = :u');
            $st->execute([':id' => $commandId, ':u' => $userId]);
            $v = $st->fetchColumn();

            return $v !== false && $v !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /** A plug reported its switch state: any command asking for exactly that state is finished. */
    private function confirmSwitch(int $userId, string $plug, bool $on): void
    {
        try {
            $this->db->prepare('UPDATE plug_commands SET done_at = :n WHERE user_id = :u AND plug = :p AND done_at IS NULL AND want_on = :w')
                ->execute([':n' => gmdate('Y-m-d H:i:s'), ':u' => $userId, ':p' => $plug, ':w' => $on ? 1 : 0]);
        } catch (\Throwable) {
            // no command table yet
        }
    }

    /** Gives a plug a name ("Dryer"); an empty name goes back to the default. */
    public function rename(int $userId, string $plug, string $label): bool
    {
        $label = mb_substr(trim($label), 0, 60);
        try {
            if ($label === '') {
                return $this->db->prepare('DELETE FROM plug_labels WHERE user_id = :u AND plug = :p')->execute([':u' => $userId, ':p' => $plug]);
            }
            $up = $this->db->prepare('UPDATE plug_labels SET label = :l WHERE user_id = :u AND plug = :p');
            $up->execute([':l' => $label, ':u' => $userId, ':p' => $plug]);
            if ($up->rowCount() === 0) {
                $chk = $this->db->prepare('SELECT 1 FROM plug_labels WHERE user_id = :u AND plug = :p');
                $chk->execute([':u' => $userId, ':p' => $plug]);
                if ($chk->fetchColumn() === false) {
                    $this->db->prepare('INSERT INTO plug_labels (user_id, plug, label) VALUES (:u, :p, :l)')->execute([':u' => $userId, ':p' => $plug, ':l' => $label]);
                }
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Finds a plug by what the user said: its exact id, its name (case-insensitive), or the end of its id. Null when nothing (or more than one) matches.
     *
     * @param list<array{plug:string,label:string}> $plugs
     */
    public static function match(array $plugs, string $what): ?string
    {
        $w = mb_strtolower(trim($what));
        if ($w === '') {
            return null;
        }
        foreach (['plug', 'label'] as $field) {
            $hits = array_values(array_filter($plugs, static fn (array $p): bool => mb_strtolower($p[$field]) === $w));
            if (count($hits) === 1) {
                return $hits[0]['plug'];
            }
        }
        $hits = array_values(array_filter($plugs, static fn (array $p): bool => str_ends_with(mb_strtolower($p['plug']), $w) || str_contains(mb_strtolower($p['label']), $w)));

        return count($hits) === 1 ? $hits[0]['plug'] : null;
    }

    /** Saved programme names of every plug: plug => [{name, minutes, kwh}]. Empty when the table is missing. @return array<string, list<array{name:string, minutes:int, kwh:float}>> */
    public function programmeNames(int $userId): array
    {
        try {
            $st = $this->db->prepare('SELECT plug, name, minutes, kwh FROM plug_programmes WHERE user_id = :u ORDER BY id');
            $st->execute([':u' => $userId]);
            $out = [];
            foreach ($st->fetchAll() as $r) {
                $out[(string) $r['plug']][] = ['name' => (string) $r['name'], 'minutes' => (int) $r['minutes'], 'kwh' => (float) $r['kwh']];
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /** Turns the "tell me when it is done" push for one person and plug on or off. False when the table is missing. */
    public function doneSubscribe(int $userId, string $plug, bool $on): bool
    {
        try {
            $this->db->prepare('DELETE FROM plug_done_notify WHERE user_id = :u AND plug = :p')->execute([':u' => $userId, ':p' => $plug]);
            if (!$on) {
                return true;
            }

            return $this->db->prepare('INSERT INTO plug_done_notify (user_id, plug, created_at) VALUES (:u, :p, :c)')->execute([':u' => $userId, ':p' => $plug, ':c' => gmdate('Y-m-d H:i:s')]);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Who asked to be told when which plug is done: user, plug, since (unix) and the start (unix) of the last run announced.
     *
     * @return list<array{user_id:int, plug:string, since:int, notified:?int}>
     */
    public function doneSubscriptions(?int $userId = null): array
    {
        try {
            $st = $this->db->prepare('SELECT user_id, plug, created_at, notified_run_start FROM plug_done_notify' . ($userId === null ? '' : ' WHERE user_id = :u'));
            $st->execute($userId === null ? [] : [':u' => $userId]);
            $utc = new DateTimeZone('UTC');

            return array_map(static fn (array $r): array => [
                'user_id'  => (int) $r['user_id'],
                'plug'     => (string) $r['plug'],
                'since'    => (new DateTimeImmutable((string) $r['created_at'], $utc))->getTimestamp(),
                'notified' => $r['notified_run_start'] === null ? null : (new DateTimeImmutable((string) $r['notified_run_start'], $utc))->getTimestamp(),
            ], $st->fetchAll());
        } catch (\Throwable) {
            return [];
        }
    }

    /** Claims the announcement of the run that started at $startTs for this person and plug: true for the one caller that gets it (overlapping runs never announce twice). */
    public function claimDone(int $userId, string $plug, int $startTs): bool
    {
        try {
            $st = $this->db->prepare('UPDATE plug_done_notify SET notified_run_start = :s WHERE user_id = :u AND plug = :p AND (notified_run_start IS NULL OR notified_run_start < :s2)');
            $at = gmdate('Y-m-d H:i:s', $startTs);
            $st->execute([':s' => $at, ':s2' => $at, ':u' => $userId, ':p' => $plug]);

            return $st->rowCount() === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The programme names the user gave single runs ("that run was Cotton 30"): plug => [run start (unix, UTC) => name]. Empty when the table is missing.
     *
     * @return array<string, array<int,string>>
     */
    public function runLabels(int $userId): array
    {
        try {
            $st = $this->db->prepare('SELECT plug, run_start, name FROM plug_run_labels WHERE user_id = :u');
            $st->execute([':u' => $userId]);
            $out = [];
            foreach ($st->fetchAll() as $r) {
                $out[(string) $r['plug']][(new DateTimeImmutable((string) $r['run_start'], new DateTimeZone('UTC')))->getTimestamp()] = (string) $r['name'];
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /** Gives one run (by its start, unix UTC) the name of the programme it was; an empty name removes the label. False when the table is missing. */
    public function labelRun(int $userId, string $plug, int $startTs, string $name): bool
    {
        $name = mb_substr(trim($name), 0, 60);
        $at   = gmdate('Y-m-d H:i:s', $startTs);
        try {
            $this->db->prepare('DELETE FROM plug_run_labels WHERE user_id = :u AND plug = :p AND run_start = :s')->execute([':u' => $userId, ':p' => $plug, ':s' => $at]);
            if ($name === '') {
                return true;
            }

            return $this->db->prepare('INSERT INTO plug_run_labels (user_id, plug, run_start, name) VALUES (:u, :p, :s, :n)')->execute([':u' => $userId, ':p' => $plug, ':s' => $at, ':n' => $name]);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Names a programme by its typical length and energy: replaces the saved programme of that plug nearest to it (the same one, renamed), else adds one. An empty name
     * removes it. Returns false when the table is missing.
     */
    public function saveProgrammeName(int $userId, string $plug, string $name, int $minutes, float $kwh): bool
    {
        $name = mb_substr(trim($name), 0, 60);
        try {
            $st = $this->db->prepare('SELECT id, minutes, kwh FROM plug_programmes WHERE user_id = :u AND plug = :p');
            $st->execute([':u' => $userId, ':p' => $plug]);
            $near = null;
            foreach ($st->fetchAll() as $r) {
                $d = max(abs($minutes - (int) $r['minutes']) / max(1, max($minutes, (int) $r['minutes'])), abs($kwh - (float) $r['kwh']) / max(0.001, max($kwh, (float) $r['kwh'])));
                if ($d <= PlugProfile::SAME_PROGRAMME * 1.5 && ($near === null || $d < $near['d'])) {
                    $near = ['id' => (int) $r['id'], 'd' => $d];
                }
            }
            if ($near !== null) {
                if ($name === '') {
                    return $this->db->prepare('DELETE FROM plug_programmes WHERE id = :id AND user_id = :u')->execute([':id' => $near['id'], ':u' => $userId]);
                }

                return $this->db->prepare('UPDATE plug_programmes SET name = :n, minutes = :m, kwh = :k WHERE id = :id AND user_id = :u')
                    ->execute([':n' => $name, ':m' => $minutes, ':k' => $kwh, ':id' => $near['id'], ':u' => $userId]);
            }
            if ($name === '') {
                return true;
            }

            return $this->db->prepare('INSERT INTO plug_programmes (user_id, plug, name, minutes, kwh) VALUES (:u, :p, :n, :m, :k)')
                ->execute([':u' => $userId, ':p' => $plug, ':n' => $name, ':m' => $minutes, ':k' => $kwh]);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The kept readings of one plug in [fromTs, toTs], oldest first (the history keeps a row on every change in power and one a minute while steady).
     *
     * @return list<array{ts:int, watts:float, wh:?float}>
     */
    public function readings(int $userId, string $plug, int $fromTs, int $toTs): array
    {
        try {
            $st = $this->db->prepare('SELECT recorded_at, watts, total_wh FROM plug_readings WHERE user_id = :u AND plug = :p AND recorded_at >= :f AND recorded_at <= :t ORDER BY recorded_at');
            $st->execute([':u' => $userId, ':p' => $plug, ':f' => gmdate('Y-m-d H:i:s', $fromTs), ':t' => gmdate('Y-m-d H:i:s', $toTs)]);
            $rows = $st->fetchAll();
        } catch (\Throwable) {
            return [];
        }
        $utc = new DateTimeZone('UTC');

        return array_map(static fn (array $r): array => [
            'ts' => (new DateTimeImmutable((string) $r['recorded_at'], $utc))->getTimestamp(),
            'watts' => (float) $r['watts'],
            'wh' => $r['total_wh'] !== null ? (float) $r['total_wh'] : null,
        ], $rows);
    }

    /** Every plug that has reported, newest first by name: id, name, latest watts, on/off and how long ago. @return list<array<string,mixed>> */
    public function plugs(int $userId): array
    {
        try {
            $st = $this->db->prepare(
                'SELECT r.plug, r.recorded_at, r.watts, r.is_on, r.voltage, l.label
                 FROM plug_readings r
                 JOIN (SELECT plug, MAX(recorded_at) AS m FROM plug_readings WHERE user_id = :u1 GROUP BY plug) x ON x.plug = r.plug AND x.m = r.recorded_at
                 LEFT JOIN plug_labels l ON l.user_id = r.user_id AND l.plug = r.plug
                 WHERE r.user_id = :u2 ORDER BY r.plug'
            );
            $st->execute([':u1' => $userId, ':u2' => $userId]);
            $rows = $st->fetchAll();
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($rows as $r) {
            if (isset($seen[$r['plug']])) {
                continue;   // two readings in the same second
            }
            $seen[$r['plug']] = true;
            $at    = new DateTimeImmutable((string) $r['recorded_at'], new DateTimeZone('UTC'));
            $out[] = [
                'plug'      => (string) $r['plug'],
                'label'     => $r['label'] !== null && $r['label'] !== '' ? (string) $r['label'] : 'Plug ' . substr((string) $r['plug'], -4),
                'named'     => $r['label'] !== null && $r['label'] !== '',
                'watts'     => (float) $r['watts'],
                'on'        => $r['is_on'] === null ? null : (bool) $r['is_on'],
                'voltage'   => $r['voltage'] !== null ? (float) $r['voltage'] : null,
                'age_s'     => max(0, time() - $at->getTimestamp()),
            ];
        }

        return $out;
    }

    /**
     * The local-time window of a period: [from, to) in UTC plus the bucket ("hour" for a day, "day" otherwise) and its label.
     *
     * @return array{from:DateTimeImmutable, to:DateTimeImmutable, bucket:string, label:string}
     */
    public static function window(string $period, ?DateTimeImmutable $now = null): array
    {
        $tz  = new DateTimeZone(self::TZ);
        $now = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone($tz);
        $today = $now->setTime(0, 0);
        switch ($period) {
            case 'week':
                return ['from' => $today->modify('-6 days'), 'to' => $now, 'bucket' => 'day', 'label' => 'last 7 days'];
            case 'month':
                return ['from' => $today->modify('-29 days'), 'to' => $now, 'bucket' => 'day', 'label' => 'last 30 days'];
            case 'yesterday':
                return ['from' => $today->modify('-1 day'), 'to' => $today, 'bucket' => 'hour', 'label' => 'yesterday'];
            default:
                return ['from' => $today, 'to' => $now, 'bucket' => 'hour', 'label' => 'today'];
        }
    }

    /**
     * Energy per hour for one plug over [from, to): from the plug's own energy counter where two neighbouring readings both have it (a counter that went down was
     * reset: that step counts as the watts instead), otherwise watts × time (a gap longer than 15 min holds a reading no longer than that). Keys are UTC hours.
     *
     * @return array<string,float> 'Y-m-d H:00:00' (UTC) => kWh
     */
    public function hourlyKwh(int $userId, string $plug, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        try {
            $st = $this->db->prepare(
                'SELECT recorded_at, watts, total_wh FROM plug_readings WHERE user_id = :u AND plug = :p AND recorded_at >= :f AND recorded_at <= :t ORDER BY recorded_at'
            );
            $st->execute([':u' => $userId, ':p' => $plug, ':f' => $from->setTimezone(new DateTimeZone('UTC'))->modify('-1 hour')->format('Y-m-d H:i:s'), ':t' => $to->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
            $rows = $st->fetchAll();
        } catch (\Throwable) {
            return [];
        }
        $utc  = new DateTimeZone('UTC');
        $fromTs = $from->getTimestamp();
        $out  = [];
        $prev = null;
        foreach ($rows as $r) {
            $ts = (new DateTimeImmutable((string) $r['recorded_at'], $utc))->getTimestamp();
            if ($prev !== null && $ts > $prev['ts'] && $ts > $fromTs) {
                $dt = $ts - $prev['ts'];
                if ($prev['wh'] !== null && $r['total_wh'] !== null && (float) $r['total_wh'] >= $prev['wh'] && $dt <= 6 * 3600) {
                    $kwh = ((float) $r['total_wh'] - $prev['wh']) / 1000.0;
                } else {
                    $kwh = ((float) $r['watts'] * min($dt, self::MAX_GAP)) / 3_600_000.0;
                }
                // Spread across the hours the step covers (usually one), so a long step doesn't land in a single hour.
                $start = max($prev['ts'], $fromTs);
                $span  = $ts - $start;
                if ($span > 0) {
                    $perSec = $kwh / ($ts - $prev['ts']);
                    for ($cur = $start; $cur < $ts;) {
                        $hourEnd = (int) (floor($cur / 3600) + 1) * 3600;
                        $seg     = min($ts, $hourEnd) - $cur;
                        $key     = gmdate('Y-m-d H:00:00', $cur);
                        $out[$key] = ($out[$key] ?? 0.0) + $perSec * $seg;
                        $cur += $seg;
                    }
                }
            }
            $prev = ['ts' => $ts, 'wh' => $r['total_wh'] !== null ? (float) $r['total_wh'] : null];
        }

        return $out;
    }

    /**
     * The card: per plug its name, power now, energy and cost for the period and the bars (hourly for a day, daily for a week / month).
     *
     * @param ?callable(DateTimeImmutable,DateTimeImmutable):array<int,float> $priceFor kr/kWh by UTC hour timestamp for [from, to); null = no cost
     *
     * @return array<string,mixed>
     */
    public function card(int $userId, string $period = 'today', ?callable $priceFor = null, ?DateTimeImmutable $now = null): array
    {
        $win   = self::window($period, $now);
        $tz    = new DateTimeZone(self::TZ);
        $utc   = new DateTimeZone('UTC');
        $plugs = $this->plugs($userId);
        $prices = [];
        if ($priceFor !== null) {
            try {
                $prices = $priceFor($win['from'], $win['to']);
            } catch (\Throwable) {
                $prices = [];
            }
        }

        // The bars' slots, local: 24 hours of the day, or one per local day.
        $slots = [];
        if ($win['bucket'] === 'hour') {
            for ($h = 0; $h < 24; $h++) {
                $slots[$win['from']->setTime($h, 0)->format('Y-m-d H')] = ['label' => (string) $h, 'kwh' => 0.0];
            }
        } else {
            for ($d = $win['from']; $d < $win['to']; $d = $d->modify('+1 day')) {
                $slots[$d->format('Y-m-d')] = ['label' => $d->format('j/n'), 'kwh' => 0.0];
            }
        }

        $cards   = [];
        $totalKwh = 0.0;
        $totalCost = 0.0;
        $costKnown = $prices !== [];
        foreach ($plugs as $p) {
            $hourly = $this->hourlyKwh($userId, $p['plug'], $win['from'], $win['to']);
            $s = $slots;
            $kwh = 0.0;
            $cost = 0.0;
            $costOk = $costKnown;
            foreach ($hourly as $hourKey => $v) {
                $t     = new DateTimeImmutable($hourKey, $utc);
                $local = $t->setTimezone($tz);
                $slot  = $win['bucket'] === 'hour' ? $local->format('Y-m-d H') : $local->format('Y-m-d');
                if (!isset($s[$slot])) {
                    continue;
                }
                $s[$slot]['kwh'] += $v;
                $kwh += $v;
                if ($costKnown) {
                    $price = $prices[$t->getTimestamp()] ?? null;
                    if ($price === null) {
                        $costOk = false;
                    } else {
                        $cost += $v * $price;
                    }
                }
            }
            $totalKwh += $kwh;
            $totalCost += $costOk ? $cost : 0.0;
            $cards[] = $p + [
                'kwh'    => round($kwh, 3),
                'cost'   => $costOk ? round($cost, 2) : null,
                'bars'   => array_values(array_map(static fn (array $x): array => ['l' => $x['label'], 'k' => round($x['kwh'], 3)], $s)),
            ];
        }
        usort($cards, static fn (array $a, array $b): int => $b['kwh'] <=> $a['kwh']);

        return [
            'kind'      => 'plug_power',
            'title'     => 'Plug power · ' . $win['label'],
            'period'    => in_array($period, ['yesterday', 'week', 'month'], true) ? $period : 'today',
            'bucket'    => $win['bucket'],
            'from'      => $win['from']->format('Y-m-d'),   // first and last LOCAL day of the period, for the card's date line
            'to'        => $win['to']->modify('-1 second')->format('Y-m-d'),
            'plugs'     => $cards,
            'total_kwh' => round($totalKwh, 3),
            'total_cost' => $costKnown && $cards !== [] ? round($totalCost, 2) : null,
            'live_watts' => round(array_sum(array_map(static fn (array $p): float => $p['age_s'] < 600 && $p['on'] !== false ? $p['watts'] : 0.0, $plugs)), 1),
            'setup'     => $plugs === [] ? ($this->available() ? 'no_plugs' : 'no_tables') : null,
        ];
    }

    /**
     * General consumption statistics of one plug over the last 30 days (see PlugStats): the card behind a tap on a plug in the consumption view.
     *
     * @param ?callable(DateTimeImmutable,DateTimeImmutable):array<int,float> $priceFor kr/kWh by UTC hour timestamp for [from, to); null = no cost
     *
     * @return array<string,mixed>|null null when the plug is not one of the user's
     */
    public function stats(int $userId, string $plug, ?callable $priceFor = null, ?DateTimeImmutable $now = null): ?array
    {
        $known = null;
        foreach ($this->plugs($userId) as $p) {
            if ($p['plug'] === $plug) {
                $known = $p;
            }
        }
        if ($known === null) {
            return null;
        }
        $now   = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $nowTs = $now->getTimestamp();
        $start = $now->setTimezone(new DateTimeZone(self::TZ))->setTime(0, 0)->modify('-29 days');
        $prices = [];
        if ($priceFor !== null) {
            try {
                $prices = $priceFor($start, $now);
            } catch (\Throwable) {
                $prices = [];
            }
        }
        $stats = PlugStats::compute($this->readings($userId, $plug, $start->getTimestamp() - 3600, $nowTs), $nowTs, $prices, self::TZ);

        return $stats + ['plug' => $plug, 'label' => $known['label'], 'watts' => $known['watts'], 'on' => $known['on'], 'age_s' => $known['age_s']];
    }
}
