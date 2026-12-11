<?php

declare(strict_types=1);

namespace App\Home;

use App\Energy\PowerPrices;
use DateTimeImmutable;

/** All-in kr/kWh by UTC hour for the plug cards, kept 10 minutes in a temp file (an open card re-reads every few seconds; each lookup is 3 calls to Energi Data Service). */
final class PlugPrices
{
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
