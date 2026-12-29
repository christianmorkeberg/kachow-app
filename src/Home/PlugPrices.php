<?php

declare(strict_types=1);

namespace App\Home;

use App\Energy\PowerPrices;
use DateTimeImmutable;

/** All-in kr/kWh by UTC hour for the plug cards, kept 10 minutes in a temp file (an open card re-reads every few seconds; each lookup is 3 calls to Energi Data Service). */
final class PlugPrices
{
    /**
     * The price line's detail for the plug card: every quarter from the current hour on ([[ts, kr/kWh], …]) and, per quarter of the day (0 = 00:00 … 95 = 23:45, Danish time), the
     * average all-in price over the last $days days up to now ([index => kr/kWh]) — the context for "is this quarter expensive for this time of day". Kept 10 minutes in a temp
     * file, like the hourly map. Empty arrays when the prices cannot be had (the card then simply has no detail).
     *
     * @return array{quarters:list<array{0:int,1:float}>, avg:array<int,float>}
     */
    public static function quarterContext(PowerPrices $prices, int $now, int $days = 30): array
    {
        $file = sys_get_temp_dir() . '/kachow-plug-quarters-' . md5((int) floor($now / 900) . '|' . $days . '|' . $prices->markup()) . '.json';
        if (is_file($file) && time() - (int) filemtime($file) < 600 && is_array($c = json_decode((string) file_get_contents($file), true)) && isset($c['quarters'], $c['avg'])) {
            return ['quarters' => $c['quarters'], 'avg' => array_map('floatval', array_combine(array_map('intval', array_keys($c['avg'])), array_values($c['avg'])) ?: [])];
        }
        try {
            $rows = $prices->quarters(new DateTimeImmutable('@' . ((int) (floor($now / 900) * 900) - $days * 86400)), (new DateTimeImmutable('@' . (int) (floor($now / 3600) * 3600)))->modify('+2 days'));
        } catch (\Throwable $e) {
            return ['quarters' => [], 'avg' => []];
        }
        $res = self::quarterSummary($rows, $now, $days);
        if ($res['quarters'] !== []) {
            @file_put_contents($file, json_encode($res), LOCK_EX);
        }

        return $res;
    }

    /**
     * Pure part of quarterContext: the quarters from the current hour on, and the per-quarter-of-day average of the quarters before the current one within $days days.
     *
     * @param list<array{ts:int, local:string, total:float}> $rows
     *
     * @return array{quarters:list<array{0:int,1:float}>, avg:array<int,float>}
     */
    public static function quarterSummary(array $rows, int $now, int $days = 30): array
    {
        $fromHour = (int) (floor($now / 3600) * 3600);
        $thisQ    = (int) (floor($now / 900) * 900);
        $sum      = $cnt = [];
        $ahead    = [];
        foreach ($rows as $r) {
            if ($r['ts'] >= $fromHour) {
                $ahead[] = [$r['ts'], $r['total']];
            }
            if ($r['ts'] < $thisQ && $r['ts'] >= $thisQ - $days * 86400) {
                $k        = (int) substr($r['local'], 11, 2) * 4 + intdiv((int) substr($r['local'], 14, 2), 15);
                $sum[$k]  = ($sum[$k] ?? 0.0) + $r['total'];
                $cnt[$k]  = ($cnt[$k] ?? 0) + 1;
            }
        }
        $avg = [];
        foreach ($sum as $k => $v) {
            $avg[$k] = round($v / $cnt[$k], 3);
        }
        ksort($avg);

        return ['quarters' => $ahead, 'avg' => $avg];
    }

    /** Where the plug chart ends: tomorrow 24:00 Danish time (unix seconds, exclusive). */
    public static function chartEnd(int $now): int
    {
        return (new DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(PowerPrices::TZ))->modify('midnight +2 days')->getTimestamp();
    }

    /**
     * The FORECAST all-in price for the hours the published prices do not cover yet (typically tomorrow before the ~13:00 auction), up to the end of tomorrow (Danish midnight):
     * [[ts, kr/kWh], …] after the last published hour. Empty when everything up to then is published, no forecast is set up, or the service fails (logged) — the card just has no forecast.
     *
     * @param array<int,float> $published kr/kWh by UTC hour (PlugPrices::map)
     * @param int $tailHours how many hours past tomorrow midnight to fetch too — for costing runs that start before midnight and end after it (the chart itself stops at midnight)
     *
     * @return list<array{0:int,1:float}>
     */
    public static function forecast(PowerPrices $prices, ?\App\Energy\SpotForecast $forecast, array $published, int $now, int $tailHours = 0): array
    {
        if ($forecast === null) {
            return [];
        }
        $nowH  = (int) (floor($now / 3600) * 3600);
        $last  = $published === [] ? $nowH - 3600 : max(array_keys($published));
        $end   = self::chartEnd($now) + $tailHours * 3600;   // exclusive: tomorrow 24:00 (+ the tail a run that starts before then needs to be priced to its end)
        if ($last >= $end - 3600) {
            return [];
        }
        try {
            $spot = array_values(array_filter($forecast->hours(), static fn (array $r): bool => $r['ts'] > $last && $r['ts'] >= $nowH && $r['ts'] < $end));
            $out  = [];
            foreach ($prices->forecastAllIn($spot) as $r) {
                $out[] = [$r['ts'], $r['total']];
            }

            return $out;
        } catch (\Throwable $e) {
            error_log('plug price forecast unavailable: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * kr/kWh by UTC hour for [from, to). Refetched sooner when the cached prices stop short of the hour being asked about. One retry on a timeout; a failure is logged and thrown.
     *
     * @return array<int,float>
     */
    public static function map(PowerPrices $prices, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        // The key carries the user's supplier markup, so two users (or a changed setting) never share prices.
        $file   = sys_get_temp_dir() . '/kachow-plug-prices-' . md5($from->format('c') . '|' . (int) floor($to->getTimestamp() / 3600) . '|' . $prices->markup()) . '.json';
        // Prices are only published up to about tomorrow evening, so a range reaching two days ahead can never be "covered": ask only that they reach the present hour.
        $needTs = min((int) (floor($to->getTimestamp() / 3600) * 3600), (int) (floor(time() / 3600) * 3600));
        $cached = is_file($file) && time() - (int) filemtime($file) < 600 ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($cached) && $cached !== [] && max(array_map('intval', array_keys($cached))) >= $needTs - 3600) {
            return array_map('floatval', array_combine(array_map('intval', array_keys($cached)), array_values($cached)));
        }
        for ($try = 1; ; $try++) {
            try {
                $res = $prices->hours($from, $to);
                break;
            } catch (\Throwable $e) {
                if ($try >= 2) {
                    error_log('plug prices unavailable: ' . $e->getMessage());
                    throw $e;
                }
                usleep(400000);
            }
        }
        $map = [];
        foreach ($res['hours'] as $h) {
            $map[(int) $h['ts']] = (float) $h['total'];
        }
        if ($map !== []) {
            @file_put_contents($file, json_encode($map), LOCK_EX);
        }

        return $map;
    }
}
