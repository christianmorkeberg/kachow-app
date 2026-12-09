<?php

declare(strict_types=1);

namespace App\Home;

use DateTimeImmutable;
use DateTimeZone;

/**
 * What a white good (dryer, washer, dishwasher …) typically does, from the readings of its plug: finds its RUNS (stretches of real power use), averages them into
 * one profile (watts by minute since the start), and maps that profile onto the hourly electricity price: what a run would cost if it started now or at each hour
 * ahead. Pure over the readings and prices it is given (PlugPower fetches the readings).
 */
final class PlugProfile
{
    /** Power at or above this is "running" (a standby plug sits at 0–3 W). */
    public const RUN_W = 15.0;
    /** A dip below RUN_W (or missing readings) up to this long stays inside the run: heaters cycle, programs pause. */
    public const GAP_S = 600;
    /** Shorter or smaller than this is a blip, not a run. */
    public const MIN_RUN_S = 600;
    public const MIN_RUN_KWH = 0.02;
    /** Longer than this is an always-on load (freezer), not a programme. */
    public const MAX_RUN_S = 8 * 3600;
    /** A reading counts for at most this long when the next one is far away. */
    private const HOLD_S = 600;

    /**
     * Runs in a time-ordered list of readings.
     *
     * @param list<array{ts:int, watts:float, wh:?float}> $readings
     *
     * @return list<array{start:int, end:int, minutes:int, kwh:float, peak:float, w:list<float>}> w = watts for each minute since the start
     */
    public static function runs(array $readings): array
    {
        $runs = [];
        $cur  = null;   // [first index, last active index]
        $n    = count($readings);
        for ($i = 0; $i < $n; $i++) {
            if ($readings[$i]['watts'] < self::RUN_W) {
                continue;
            }
            if ($cur !== null && $readings[$i]['ts'] - $readings[$cur[1]]['ts'] <= self::GAP_S) {
                $cur[1] = $i;
                continue;
            }
            if ($cur !== null) {
                $runs[] = $cur;
            }
            $cur = [$i, $i];
        }
        if ($cur !== null) {
            $runs[] = $cur;
        }

        $out = [];
        foreach ($runs as [$a, $b]) {
            $start = $readings[$a]['ts'];
            // The run ends when the last active reading stops holding: at the next reading, or a minute on when it is the last one.
            $next = $readings[$b + 1]['ts'] ?? ($readings[$b]['ts'] + 60);
            $end  = min($next, $readings[$b]['ts'] + self::HOLD_S);
            $dur  = $end - $start;
            if ($dur < self::MIN_RUN_S || $dur > self::MAX_RUN_S) {
                continue;
            }
            $minutes = (int) ceil($dur / 60);
            // Watts per minute, each reading held until the next (at most HOLD_S), 0 beyond that.
            $w = array_fill(0, $minutes, 0.0);
            $j = $a;
            for ($m = 0; $m < $minutes; $m++) {
                $t = $start + $m * 60 + 30;   // the middle of the minute
                while ($j + 1 <= $b + 1 && isset($readings[$j + 1]) && $readings[$j + 1]['ts'] <= $t) {
                    $j++;
                }
                $age = $t - $readings[$j]['ts'];
                $w[$m] = $age >= 0 && $age <= self::HOLD_S ? $readings[$j]['watts'] : 0.0;
            }
            $kwh = array_sum($w) / 60000.0;
            // The plug's own counter is the better energy where it has both ends.
            $w0 = $readings[$a]['wh'];
            $w1 = $readings[$b]['wh'];
            if ($w0 !== null && $w1 !== null && $w1 >= $w0) {
                $kwh = ($w1 - $w0) / 1000.0;
            }
            if ($kwh < self::MIN_RUN_KWH) {
                continue;
            }
            $out[] = ['start' => $start, 'end' => $end, 'minutes' => $minutes, 'kwh' => $kwh, 'peak' => max($w), 'w' => $w];
        }

        return $out;
    }

    /**
     * One typical run from several: the mean watts over the stretch most runs reach (the median length), with the lowest / highest run around it.
     *
     * @param list<array{minutes:int, kwh:float, peak:float, w:list<float>}> $runs
     *
     * @return array{typical_min:int, bucket_min:int, kwh:float, peak:float, curve:list<array{m:int,w:float,lo:float,hi:float}>}|null
     */
    public static function profile(array $runs): ?array
    {
        if ($runs === []) {
            return null;
        }
        $mins = array_column($runs, 'minutes');
        sort($mins);
        $typical = $mins[(int) floor((count($mins) - 1) / 2)];
        $bucket  = max(1, (int) ceil($typical / 80));   // at most ~80 points
        $curve   = [];
        for ($b0 = 0; $b0 < $typical; $b0 += $bucket) {
            $means = [];
            for ($k = 0; $k < count($runs); $k++) {
                $seg = array_slice($runs[$k]['w'], $b0, $bucket);
                if (count($seg) === $bucket || ($seg !== [] && $b0 + $bucket >= $typical)) {
                    $means[] = array_sum($seg) / count($seg);
                }
            }
            if ($means === []) {
                break;
            }
            $curve[] = ['m' => $b0, 'w' => round(array_sum($means) / count($means), 1), 'lo' => round(min($means), 1), 'hi' => round(max($means), 1)];
        }
        // Energy of the typical run = the mean curve integrated.
        $kwh = 0.0;
        foreach ($curve as $c) {
            $kwh += $c['w'] * $bucket / 60000.0;
        }
        $kwhs = array_column($runs, 'kwh');
        sort($kwhs);

        return [
            'typical_min' => $typical,
            'bucket_min'  => $bucket,
            'kwh'         => round($kwh, 3),
            'kwh_median'  => round($kwhs[(int) floor((count($kwhs) - 1) / 2)], 3),
            'peak'        => round(max(array_column($curve, 'w')), 1),
            'curve'       => $curve,
        ];
    }

    /**
     * What one typical run costs if it starts at each of the given moments (the first is "now", the others whole hours ahead), with the hourly all-in prices. A start
     * whose run reaches into an hour without a price is left out.
     *
     * @param array{bucket_min:int, curve:list<array{m:int,w:float}>} $profile
     * @param array<int,float> $prices kr/kWh by UTC hour timestamp
     * @param list<int> $starts unix timestamps
     *
     * @return list<array{ts:int, cost:float}>
     */
    public static function startCosts(array $profile, array $prices, array $starts): array
    {
        $out = [];
        foreach ($starts as $s) {
            $cost = 0.0;
            $ok   = true;
            foreach ($profile['curve'] as $c) {
                // The bucket's energy, spread over the hours the bucket falls in (a bucket is short: use its middle).
                $t    = $s + ($c['m'] + $profile['bucket_min'] / 2) * 60;
                $hour = (int) (floor($t / 3600) * 3600);
                if (!isset($prices[$hour])) {
                    $ok = false;
                    break;
                }
                $cost += $c['w'] * $profile['bucket_min'] / 60000.0 * $prices[$hour];
            }
            if ($ok) {
                $out[] = ['ts' => (int) $s, 'cost' => round($cost, 2)];
            }
        }

        return $out;
    }

    /**
     * The card: per plug that has runs in the period, its typical profile, its runs, and what a run costs now / at each hour ahead.
     *
     * @param list<array{plug:string,label:string}> $plugs
     * @param array<string, list<array{ts:int, watts:float, wh:?float}>> $readingsByPlug
     * @param array<int,float> $prices
     *
     * @return array<string,mixed>
     */
    public static function card(array $plugs, array $readingsByPlug, array $prices, int $now, int $days, string $tz = 'Europe/Copenhagen'): array
    {
        $zone = new DateTimeZone($tz);
        // Candidate starts: now, then each whole hour ahead up to a day and a half.
        $starts = [$now];
        for ($t = (int) (floor($now / 3600) * 3600) + 3600; $t <= $now + 36 * 3600; $t += 3600) {
            $starts[] = $t;
        }
        $cards = [];
        foreach ($plugs as $p) {
            $runs = self::runs($readingsByPlug[$p['plug']] ?? []);
            $prof = self::profile($runs);
            if ($prof === null) {
                continue;
            }
            $costs = $prices === [] ? [] : self::startCosts($prof, $prices, $starts);
            $nowCost = null;
            $best = null;
            foreach ($costs as $c) {
                if ($c['ts'] === $now) {
                    $nowCost = $c['cost'];
                }
                if ($best === null || $c['cost'] < $best['cost']) {
                    $best = $c;
                }
            }
            $recent = array_slice(array_reverse($runs), 0, 6);
            $cards[] = [
                'plug'        => $p['plug'],
                'label'       => $p['label'],
                'runs'        => count($runs),
                'typical_min' => $prof['typical_min'],
                'bucket_min'  => $prof['bucket_min'],
                'kwh'         => $prof['kwh'],
                'kwh_median'  => $prof['kwh_median'],
                'peak_w'      => $prof['peak'],
                'curve'       => $prof['curve'],
                'now_cost'    => $nowCost,
                'starts'      => array_map(static fn (array $c): array => [
                    'ts' => $c['ts'], 'label' => $c['ts'] === $now ? 'now' : (new DateTimeImmutable('@' . $c['ts']))->setTimezone($zone)->format('H'), 'cost' => $c['cost'],
                ], $costs),
                'best'        => $best === null ? null : ['ts' => $best['ts'], 'at' => (new DateTimeImmutable('@' . $best['ts']))->setTimezone($zone)->format('D H:i'), 'cost' => $best['cost'],
                    'saving_pct' => $nowCost !== null && $nowCost > 0 ? (int) round(100 * ($nowCost - $best['cost']) / $nowCost) : null],
                'recent'      => array_map(static fn (array $r): array => [
                    'at' => (new DateTimeImmutable('@' . $r['start']))->setTimezone($zone)->format('D j M H:i'), 'minutes' => $r['minutes'], 'kwh' => round($r['kwh'], 2), 'peak_w' => round($r['peak']),
                ], $recent),
            ];
        }
        usort($cards, static fn (array $a, array $b): int => $b['runs'] <=> $a['runs']);

        return [
            'kind'  => 'plug_profile',
            'title' => 'Appliance profiles',
            'days'  => $days,
            'plugs' => $cards,
            'prices_ok' => $prices !== [],
        ];
    }
}
