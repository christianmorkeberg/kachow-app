<?php

declare(strict_types=1);

namespace App\Home;

use DateTimeImmutable;
use DateTimeZone;

/**
 * General consumption statistics of one smart plug over the last 30 days, for appliances that have no "runs" (a coffee machine, a lamp, a TV): energy and cost per day,
 * when it is used (hour of day, weekday), how often it is used and what one use costs, and what it draws while idle. Pure over the readings and prices it is given.
 */
final class PlugStats
{
    /** Power at or above this counts as "in use" (a standby plug sits at 0-3 W). */
    public const USE_W = 15.0;
    /** Readings in use up to this far apart (heaters cycle) belong to one use. */
    public const USE_GAP_S = 300;
    /** Less energy than this is a blip, not a use. */
    public const MIN_USE_KWH = 0.003;
    /** A reading holds for at most this long when the next one is far away. */
    private const MAX_GAP = 900;

    /**
     * @param list<array{ts:int, watts:float, wh:?float}> $readings oldest first, starting an hour or so before the window
     * @param array<int,float> $prices kr/kWh by UTC hour timestamp; empty = no costs
     *
     * @return array<string,mixed>
     */
    public static function compute(array $readings, int $nowTs, array $prices, string $tz = 'Europe/Copenhagen', int $days = 30): array
    {
        $zone   = new DateTimeZone($tz);
        $today  = (new DateTimeImmutable('@' . $nowTs))->setTimezone($zone)->setTime(0, 0);
        $start  = $today->modify('-' . ($days - 1) . ' days')->getTimestamp();
        $out    = ['kind' => 'plug_stats', 'days_n' => $days, 'has_data' => false, 'prices_ok' => $prices !== []];
        $first  = null;
        foreach ($readings as $r) {
            if ($r['ts'] >= $start - 3600) {
                $first = $r['ts'];
                break;
            }
        }
        if ($first === null || $nowTs - max($first, $start) < 600) {
            return $out;
        }
        $covered = max(1.0, ($nowTs - max($first, $start)) / 86400);

        $dayK = []; $dayC = []; $dayOk = [];
        $hodK = array_fill(0, 24, 0.0);
        $dowK = array_fill(1, 7, 0.0);
        $info = [];   // hour start ts => [local day key, local hour, ISO weekday]
        $costOk = $prices !== [];
        $tot = 0.0; $totC = 0.0;
        $sbK = 0.0; $sbC = 0.0; $sbSec = 0; $sbOk = $prices !== [];
        $groups = [];   // each use: [start, end, kwh, cost|null]
        $g = null;

        $prev = null;
        foreach ($readings as $r) {
            if ($prev !== null && $r['ts'] > $prev['ts'] && $r['ts'] > $start && $prev['ts'] < $nowTs) {
                $dt = $r['ts'] - $prev['ts'];
                if ($prev['wh'] !== null && $r['wh'] !== null && $r['wh'] >= $prev['wh'] && $dt <= 6 * 3600) {
                    $kwh = ($r['wh'] - $prev['wh']) / 1000.0;
                } else {
                    $kwh = $r['watts'] * min($dt, self::MAX_GAP) / 3_600_000.0;
                }
                $perSec = $kwh / $dt;
                $a = max($prev['ts'], $start);
                $b = min($r['ts'], $nowTs);
                $active = max($prev['watts'], $r['watts']) >= self::USE_W;
                $iK = 0.0; $iC = 0.0; $iOk = $prices !== [];
                for ($cur = $a; $cur < $b;) {
                    $hs  = (int) (floor($cur / 3600) * 3600);
                    $seg = min($b, $hs + 3600) - $cur;
                    if (!isset($info[$hs])) {
                        $l = (new DateTimeImmutable('@' . $hs))->setTimezone($zone);
                        $info[$hs] = [$l->format('Y-m-d'), (int) $l->format('G'), (int) $l->format('N')];
                    }
                    [$dk, $hh, $wd] = $info[$hs];
                    $k = $perSec * $seg;
                    $dayK[$dk] = ($dayK[$dk] ?? 0.0) + $k;
                    $hodK[$hh] += $k;
                    $dowK[$wd] += $k;
                    $tot += $k;
                    $iK += $k;
                    $p = $prices[$hs] ?? null;
                    if ($p === null) {
                        $dayOk[$dk] = false;
                        $iOk = false;
                        $costOk = false;
                    } else {
                        $dayC[$dk] = ($dayC[$dk] ?? 0.0) + $k * $p;
                        $totC += $k * $p;
                        $iC += $k * $p;
                    }
                    $cur += $seg;
                }
                if ($active) {
                    if ($g === null || $a - $g['last'] > self::USE_GAP_S) {
                        if ($g !== null) {
                            $groups[] = $g;
                        }
                        $g = ['start' => $a, 'last' => $b, 'kwh' => 0.0, 'cost' => 0.0, 'ok' => $prices !== []];
                    }
                    $g['last'] = $b;
                    $g['kwh'] += $iK;
                    $g['cost'] += $iC;
                    $g['ok'] = $g['ok'] && $iOk;
                } else {
                    $sbK += $iK;
                    $sbC += $iC;
                    $sbSec += max(0, $b - $a);
                    $sbOk = $sbOk && $iOk;
                }
            }
            $prev = $r;
        }
        if ($g !== null) {
            $groups[] = $g;
        }
        $groups = array_values(array_filter($groups, static fn (array $x): bool => $x['kwh'] >= self::MIN_USE_KWH));

        // The 30 local days, empty ones included.
        $daysOut = [];
        for ($d = $today->modify('-' . ($days - 1) . ' days'); $d <= $today; $d = $d->modify('+1 day')) {
            $key = $d->format('Y-m-d');
            $daysOut[] = [
                'd' => $key,
                'l' => $d->format('j/n'),
                'k' => round($dayK[$key] ?? 0.0, 3),
                'c' => $prices !== [] && ($dayOk[$key] ?? true) ? round($dayC[$key] ?? 0.0, 3) : null,
            ];
        }
        // Local days since the first reading, per weekday: the divisor of the weekday averages.
        $dowDays = array_fill(1, 7, 0);
        $d0 = (new DateTimeImmutable('@' . max($first, $start)))->setTimezone($zone)->setTime(0, 0);
        for ($d = $d0; $d <= $today; $d = $d->modify('+1 day')) {
            $dowDays[(int) $d->format('N')]++;
        }
        $perMonth = 30 / $covered;
        $uses = count($groups);
        $mins = array_map(static fn (array $x): int => (int) max(1, round(($x['last'] - $x['start']) / 60)), $groups);
        sort($mins);
        $useKwh = array_sum(array_column($groups, 'kwh'));
        $useOk  = $groups !== [] && !in_array(false, array_column($groups, 'ok'), true);
        $useKr  = array_sum(array_column($groups, 'cost'));

        return array_merge($out, [
            'has_data'    => true,
            'covered_days' => round($covered, 1),
            'kwh'         => round($tot, 3),
            'kr'          => $costOk ? round($totC, 2) : null,
            'per_day_kwh' => round($tot / $covered, 3),
            'per_day_kr'  => $costOk ? round($totC / $covered, 2) : null,
            'month_kwh'   => round($tot * $perMonth, 2),
            'month_kr'    => $costOk ? round($totC * $perMonth, 1) : null,
            'days'        => $daysOut,
            'hours'       => array_map(static fn (float $k): float => round($k * 1000 / $covered, 2), $hodK),            // Wh per day, by local hour of the day
            'weekdays'    => array_values(array_map(static fn (int $i): float => round($dowK[$i] * 1000 / max(1, $dowDays[$i]), 1), range(1, 7))),   // Wh per day, Monday first
            'uses'        => [
                'total'     => $uses,
                'per_day'   => round($uses / $covered, 1),
                'kwh_each'  => $uses > 0 ? round($useKwh / $uses, 3) : null,
                'kr_each'   => $uses > 0 && $useOk ? round($useKr / $uses, 3) : null,
                'minutes'   => $uses > 0 ? $mins[(int) floor(($uses - 1) / 2)] : null,    // the median use
            ],
            'standby'     => [
                'watts'     => $sbSec >= 600 ? round($sbK * 3_600_000 / $sbSec, 1) : null,
                'month_kwh' => round($sbK * $perMonth, 2),
                'month_kr'  => $sbOk && $prices !== [] ? round($sbC * $perMonth, 1) : null,
                'share_pct' => $tot > 0 ? (int) round(100 * $sbK / $tot) : null,
            ],
        ]);
    }
}
