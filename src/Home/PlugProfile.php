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
     * One run's own power per bucket, on the same buckets as the programme's average curve, so the card can draw it over that curve: [mean watts per bucket, …].
     * A short last bucket is averaged over what it has.
     *
     * @param array{w:list<float|int>} $run
     * @return list<float>
     */
    public static function runCurve(array $run, int $bucket): array
    {
        $out = [];
        for ($b0 = 0, $n = count($run['w']); $b0 < $n; $b0 += $bucket) {
            $seg   = array_slice($run['w'], $b0, $bucket);
            $out[] = round(array_sum($seg) / count($seg), 1);
        }

        return $out;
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

    /** Does a run starting at $startTs touch an hour of $hours (hour timestamps as keys)? Same bucket arithmetic as startCosts. @param array{bucket_min:int, curve:list<array{m:int,w:float}>} $profile @param array<int,mixed> $hours */
    private static function usesHours(array $profile, int $startTs, array $hours): bool
    {
        foreach ($profile['curve'] as $c) {
            if (isset($hours[(int) (floor(($startTs + ($c['m'] + $profile['bucket_min'] / 2) * 60) / 3600) * 3600)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The cost of one run by start time on a 15-minute grid (the first point is "now"), as [ts, cost] pairs.
     *
     * @param array{bucket_min:int, curve:list<array{m:int,w:float}>} $profile
     * @param array<int,float> $prices
     *
     * @return list<array{ts:int, cost:float}>
     */
    public static function costCurve(array $profile, array $prices, int $now, int $horizonHours = 48): array
    {
        $starts = [$now];
        for ($t = (int) (floor($now / 900) * 900) + 900; $t <= $now + $horizonHours * 3600; $t += 900) {
            $starts[] = $t;
        }

        return self::startCosts($profile, $prices, $starts);
    }

    /**
     * The cheapest start from a cost curve; with a deadline only starts whose run ends by it (earliest wins a tie). Null when nothing fits.
     *
     * @param list<array{ts:int, cost:float}> $costs
     *
     * @return array{ts:int, cost:float}|null
     */
    public static function bestStart(array $costs, int $runSeconds, ?int $finishBy = null): ?array
    {
        $best = null;
        foreach ($costs as $c) {
            if ($finishBy !== null && $c['ts'] + $runSeconds > $finishBy) {
                continue;
            }
            if ($best === null || $c['cost'] < $best['cost'] - 0.004) {
                $best = $c;
            }
        }

        return $best;
    }

    /** How different two runs are: the larger of the relative differences in length and energy (0 = same, 1 = very different). */
    private static function dist(array $a, array $b): float
    {
        $rel = static fn (float $x, float $y): float => max($x, $y) > 0 ? abs($x - $y) / max($x, $y) : 0.0;

        return max($rel((float) $a['minutes'], (float) $b['minutes']), $rel((float) $a['kwh'], (float) $b['kwh']));
    }

    /** Runs closer than this (in length and energy) belong to one programme. */
    public const SAME_PROGRAMME = 0.22;
    /** Below this many runs a plug is not split into programmes at all. */
    public const MIN_RUNS_TO_SPLIT = 4;

    /**
     * Groups a plug's runs into PROGRAMMES — the cotton run, the eco run … — by how long they last and how much energy they use (single linkage: a run joins a group when it
     * is close to any run in it). Groups of one are pooled as "other". With fewer than MIN_RUNS_TO_SPLIT runs, or when nothing groups, it is one programme of all runs.
     *
     * @param list<array<string,mixed>> $runs
     *
     * @return list<array{runs:list<array<string,mixed>>, other:bool}> biggest group first
     */
    public static function programmes(array $runs): array
    {
        $n = count($runs);
        if ($n < self::MIN_RUNS_TO_SPLIT) {
            return $n === 0 ? [] : [['runs' => $runs, 'other' => false]];
        }
        $parent = range(0, $n - 1);
        $find = static function (int $x) use (&$parent): int {
            while ($parent[$x] !== $x) {
                $parent[$x] = $parent[$parent[$x]];
                $x = $parent[$x];
            }

            return $x;
        };
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                if (self::dist($runs[$i], $runs[$j]) <= self::SAME_PROGRAMME) {
                    $parent[$find($i)] = $find($j);
                }
            }
        }
        $groups = [];
        foreach ($runs as $i => $r) {
            $groups[$find($i)][] = $r;
        }
        $real = [];
        $other = [];
        foreach ($groups as $g) {
            if (count($g) >= 2) {
                $real[] = ['runs' => $g, 'other' => false];
            } else {
                $other[] = $g[0];
            }
        }
        if ($real === []) {
            return [['runs' => $runs, 'other' => false]];
        }
        usort($real, static fn (array $a, array $b): int => count($b['runs']) <=> count($a['runs']));
        if ($other !== []) {
            $real[] = ['runs' => $other, 'other' => true];
        }

        return $real;
    }

    /**
     * The stored name for a group: the saved programme nearest in length and energy to the group's medians (within SAME_PROGRAMME·1.5), each saved name used once.
     *
     * @param array{minutes:int, kwh:float} $centre
     * @param list<array{name:string, minutes:int, kwh:float}> $saved
     * @param list<int> $taken indexes of saved names already given out
     *
     * @return array{name:string, index:int}|null
     */
    public static function savedName(array $centre, array $saved, array $taken): ?array
    {
        $best = null;
        foreach ($saved as $i => $sv) {
            if (in_array($i, $taken, true)) {
                continue;
            }
            $d = self::dist($centre, ['minutes' => $sv['minutes'], 'kwh' => $sv['kwh']]);
            if ($d <= self::SAME_PROGRAMME * 1.5 && ($best === null || $d < $best['d'])) {
                $best = ['name' => $sv['name'], 'index' => $i, 'd' => $d];
            }
        }

        return $best === null ? null : ['name' => $best['name'], 'index' => $best['index']];
    }

    /**
     * What a run cost (kr) if its own minute-by-minute watts had started at $startTs, with the hourly prices; null when an hour has no price.
     *
     * @param array{minutes:int, w:list<float>} $run
     * @param array<int,float> $prices
     */
    public static function runCostAt(array $run, int $startTs, array $prices): ?float
    {
        $cost = 0.0;
        foreach ($run['w'] as $m => $watts) {
            if ($watts <= 0.0) {
                continue;
            }
            $hour = (int) (floor(($startTs + $m * 60 + 30) / 3600) * 3600);
            if (!isset($prices[$hour])) {
                return null;
            }
            $cost += $watts / 60000.0 * $prices[$hour];
        }

        return $cost;
    }

    /**
     * What the runs would have saved by starting at the cheapest moment within $windowH hours after the actual start (delayed start): kr, share of what they cost, runs counted.
     *
     * @param list<array<string,mixed>> $runs
     * @param array<int,float> $prices
     *
     * @return array{kr:float, pct:int, n:int}|null null when no run has prices
     */
    public static function missedSavings(array $runs, array $prices, int $windowH = 24): ?array
    {
        $saved = 0.0;
        $spent = 0.0;
        $n     = 0;
        foreach ($runs as $r) {
            $actual = self::runCostAt($r, $r['start'], $prices);
            if ($actual === null) {
                continue;
            }
            $best = $actual;
            for ($s = $r['start'] + 900; $s <= $r['start'] + $windowH * 3600; $s += 900) {
                $c = self::runCostAt($r, $s, $prices);
                if ($c !== null && $c < $best) {
                    $best = $c;
                }
            }
            $saved += $actual - $best;
            $spent += $actual;
            $n++;
        }

        return $n === 0 || $spent <= 0 ? null : ['kr' => round($saved, 2), 'pct' => (int) round(100 * $saved / $spent), 'n' => $n];
    }

    /**
     * When the runs start: counts by hour of the day (0–23) and weekday (0 = Monday), local time.
     *
     * @param list<array<string,mixed>> $runs
     *
     * @return array{hours:list<int>, days:list<int>}
     */
    public static function habits(array $runs, string $tz = 'Europe/Copenhagen'): array
    {
        $zone  = new DateTimeZone($tz);
        $hours = array_fill(0, 24, 0);
        $days  = array_fill(0, 7, 0);
        foreach ($runs as $r) {
            $d = (new DateTimeImmutable('@' . $r['start']))->setTimezone($zone);
            $hours[(int) $d->format('G')]++;
            $days[(int) $d->format('N') - 1]++;
        }

        return ['hours' => $hours, 'days' => $days];
    }

    /**
     * The programmes of one plug with their profile, names and everything the card / planner shows: [{n, name, label, other, runs, typical_min, … cost_curve, best, plan, recent}].
     *
     * @param list<array<string,mixed>> $runs
     * @param list<array{name:string, minutes:int, kwh:float}> $saved
     * @param array<int,float> $prices
     *
     * @return list<array<string,mixed>>
     */
    public static function plugProgrammes(array $runs, array $saved, array $prices, int $now, ?int $finishBy, string $tz = 'Europe/Copenhagen', array $labels = [], array $forecast = []): array
    {
        $forecast = array_diff_key($forecast, $prices);   // only hours without a published price are a forecast
        $ahead    = $prices + $forecast;
        $zone = new DateTimeZone($tz);
        $at   = static fn (int $ts, string $f): string => (new DateTimeImmutable('@' . $ts))->setTimezone($zone)->format($f);
        $out   = [];
        $taken = [];
        $n     = 0;
        // Runs the user named ("that one was Cotton 30") form the programme of that name, however alike they are to the rest. An unnamed run that looks almost the same as a named
        // one (length and energy) joins it, run by run; everything else is clustered as before.
        $byLabel = [];
        $free    = [];
        foreach ($runs as $r) {
            $lab = $labels[$r['start']] ?? null;
            if ($lab !== null && trim($lab) !== '') {
                $byLabel[mb_strtolower(trim($lab))]['name'] = trim($lab);
                $byLabel[mb_strtolower(trim($lab))]['runs'][] = $r;
            } else {
                $free[] = $r;
            }
        }
        $median = static function (array $v): float {
            sort($v);

            return (float) $v[(int) floor((count($v) - 1) / 2)];
        };
        $centres = array_map(static fn (array $lg): array => ['minutes' => $median(array_column($lg['runs'], 'minutes')), 'kwh' => $median(array_column($lg['runs'], 'kwh'))], $byLabel);
        $rest = [];
        foreach ($free as $r) {
            $best = null;
            foreach ($centres as $k => $c) {
                $d = self::dist($r, $c);
                if ($d <= self::SAME_PROGRAMME && ($best === null || $d < $best[1])) {
                    $best = [$k, $d];
                }
            }
            if ($best !== null) {
                $byLabel[$best[0]]['runs'][] = $r;
            } else {
                $rest[] = $r;
            }
        }
        $groups = self::programmes($rest);
        foreach ($byLabel as $lg) {
            usort($lg['runs'], static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
            $groups[] = ['runs' => $lg['runs'], 'other' => false, 'label' => $lg['name']];
        }
        usort($groups, static fn (array $a, array $b): int => ($a['other'] <=> $b['other']) ?: count($b['runs']) <=> count($a['runs']));
        $single = count($groups) === 1 && !$groups[0]['other'];
        foreach ($groups as $g) {
            $prof = self::profile($g['runs']);
            if ($prof === null) {
                continue;
            }
            $n++;
            $name = $g['label'] ?? null;
            if ($name === null && !$g['other']) {
                $hit = self::savedName(['minutes' => $prof['typical_min'], 'kwh' => $prof['kwh_median']], $saved, $taken);
                if ($hit !== null) {
                    $name = $hit['name'];
                    $taken[] = $hit['index'];
                }
            }
            $costs   = $prices === [] ? [] : self::costCurve($prof, $ahead, $now);
            if ($forecast !== []) {
                // The chart stops at tomorrow midnight: so do the start times (the forecast beyond it only prices the tail of a run that starts before).
                $limit = (new DateTimeImmutable('@' . $now))->setTimezone($zone)->modify('midnight +2 days')->getTimestamp();
                $costs = array_values(array_filter($costs, static fn (array $c): bool => $c['ts'] < $limit));
            }
            $isFc    = static fn (?array $c): bool => $c !== null && $forecast !== [] && self::usesHours($prof, $c['ts'], $forecast);
            $runSec  = $prof['typical_min'] * 60;
            $nowCost = $costs !== [] && $costs[0]['ts'] === $now ? $costs[0]['cost'] : null;
            $best    = self::bestStart($costs, $runSec);
            $plan    = $finishBy === null ? null : self::bestStart($costs, $runSec, $finishBy);
            $saving  = static fn (?array $b): ?int => $b !== null && $nowCost !== null && $nowCost > 0 ? (int) round(100 * ($nowCost - $b['cost']) / $nowCost) : null;
            $recent  = array_slice(array_reverse($g['runs']), 0, 6);
            $costs2  = [];
            foreach ($g['runs'] as $r) {
                $c = self::runCostAt($r, $r['start'], $prices);
                if ($c !== null) {
                    $costs2[] = $c;
                }
            }
            sort($costs2);
            $costStats = $costs2 === [] ? null : ['median' => round($costs2[(int) floor((count($costs2) - 1) / 2)], 2), 'min' => round($costs2[0], 2), 'max' => round(end($costs2), 2), 'n' => count($costs2)];
            $out[] = [
                'n'           => $n,
                'name'        => $name,
                'label'       => $name ?? ($g['other'] ? 'Other runs' : ($single ? 'All runs' : 'Programme ' . $n)),
                'other'       => $g['other'],
                'runs'        => count($g['runs']),
                'typical_min' => $prof['typical_min'],
                'bucket_min'  => $prof['bucket_min'],
                'kwh'         => $prof['kwh'],
                'kwh_median'  => $prof['kwh_median'],
                'peak_w'      => $prof['peak'],
                'curve'       => $prof['curve'],
                'now_cost'    => $nowCost,
                'cost_curve'  => array_map(static fn (array $c): array => [$c['ts'], $c['cost']], $costs),
                'best'        => $best === null ? null : ['ts' => $best['ts'], 'at' => $at($best['ts'], 'D H:i'), 'cost' => $best['cost'], 'saving_pct' => $saving($best)] + ($isFc($best) ? ['fc' => true] : []),
                'plan'        => $finishBy === null ? null : [
                    'finish_by' => $at($finishBy, 'D H:i'),
                    'start'     => $plan === null ? null : ['ts' => $plan['ts'], 'at' => $at($plan['ts'], 'D H:i'), 'cost' => $plan['cost'], 'saving_pct' => $saving($plan), 'ends' => $at($plan['ts'] + $runSec, 'H:i')] + ($isFc($plan) ? ['fc' => true] : []),
                ],
                'cost_stats'  => $costStats,
                'missed'      => $prices === [] ? null : self::missedSavings($g['runs'], $prices),
                'habits'      => self::habits($g['runs'], $tz),
                'recent'      => array_map(static function (array $r) use ($at, $prices, $prof): array {
                    $c = self::runCostAt($r, $r['start'], $prices);

                    return ['at' => $at($r['start'], 'D j M H:i'), 'minutes' => $r['minutes'], 'kwh' => round($r['kwh'], 2), 'peak_w' => round($r['peak']), 'cost' => $c === null ? null : round($c, 2),
                        'curve' => self::runCurve($r, $prof['bucket_min'])];
                }, $recent),
            ];
        }

        return $out;
    }

    /**
     * The known hourly prices from the current hour on, for the card's price line: [[hourStartTs, kr/kWh], …].
     *
     * @param array<int,float> $prices
     *
     * @return list<array{0:int,1:float}>
     */
    public static function priceHours(array $prices, int $now): array
    {
        $from = (int) (floor($now / 3600) * 3600);
        $out  = [];
        ksort($prices);
        foreach ($prices as $ts => $p) {
            if ($ts >= $from) {
                $out[] = [(int) $ts, round((float) $p, 3)];
            }
        }

        return $out;
    }

    /**
     * The card: per plug that has runs, its programmes (each with profile, cost-by-start curve, cheapest start, plan before a deadline).
     *
     * @param list<array{plug:string,label:string}> $plugs
     * @param array<string, list<array{ts:int, watts:float, wh:?float}>> $readingsByPlug
     * @param array<int,float> $prices
     * @param array<string, list<array{name:string, minutes:int, kwh:float}>> $names saved programme names by plug
     * @param array<int,float> $forecast kr/kWh by UTC hour for hours the published prices do not cover yet: used for the cost curve, the cheapest start and the plan (flagged `fc`), never for what past runs cost
     *
     * @return array<string,mixed>
     */
    public static function card(array $plugs, array $readingsByPlug, array $prices, int $now, int $days, ?int $finishBy = null, array $names = [], string $tz = 'Europe/Copenhagen', array $labels = [], array $forecast = []): array
    {
        $cards = [];
        $runsBy = [];
        $total  = 0.0;
        foreach ($plugs as $p) {
            $runsBy[$p['plug']] = self::runs($readingsByPlug[$p['plug']] ?? []);
            $total += array_sum(array_column($runsBy[$p['plug']], 'kwh'));
        }
        foreach ($plugs as $p) {
            $runs = $runsBy[$p['plug']];
            $progs = self::plugProgrammes($runs, $names[$p['plug']] ?? [], $prices, $now, $finishBy, $tz, $labels[$p['plug']] ?? [], $forecast);
            if ($progs === []) {
                continue;
            }
            $kwh = array_sum(array_column($runs, 'kwh'));
            $kr  = 0.0;
            $okc = $prices !== [];
            foreach ($runs as $r) {
                $c = self::runCostAt($r, $r['start'], $prices);
                $c === null ? $okc = false : $kr += $c;
            }
            $f = 30 / max(1, $days);
            $cards[] = [
                'plug' => $p['plug'], 'label' => $p['label'], 'runs' => count($runs), 'programmes' => $progs,
                'period' => ['kwh' => round($kwh, 2), 'kr' => $okc ? round($kr, 2) : null, 'per_month_kwh' => round($kwh * $f, 1), 'per_month_kr' => $okc ? round($kr * $f, 1) : null, 'share_pct' => $total > 0 ? (int) round(100 * $kwh / $total) : null],
            ];
        }
        usort($cards, static fn (array $a, array $b): int => $b['runs'] <=> $a['runs']);

        return [
            'kind'      => 'plug_profile',
            'title'     => 'Appliance profiles',
            'days'      => $days,
            'now'       => $now,
            'plugs'     => $cards,
            'prices_ok' => $prices !== [],
            'price_hours' => self::priceHours($prices, $now),
        ];
    }
}
