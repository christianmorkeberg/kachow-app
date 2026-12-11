<?php

declare(strict_types=1);

/**
 * Keeps the spot prices in the database. Energinet publishes the next day's prices once a day (around 13:00), so from noon this asks for tomorrow's — and, if they are not
 * out yet or the web service is busy, simply tries again next time — until tomorrow is complete; before noon it only makes sure today is. Once everything is in, a run is
 * one query and no web request. Safe to re-run any time.
 *
 *     every 15 minutes: php /home/kachowdk/assistant-app/bin/spot-prices-cron.php >/dev/null 2>&1      (or switch the system task to the dispatcher)
 *
 * The first run also fills the 30 days back that the Plugs planner and statistics use (one request); after that a run is one query. By hand: --days-back=N for another reach.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../config.php';

\App\Support\SystemTaskGuard::begin('spot_prices');

use App\Energy\EnergiDataService;
use App\Energy\PowerPrices;
use App\Energy\SpotPriceStore;

$area  = 'DK2';
$store = new SpotPriceStore();
if (!$store->available()) {
    echo "The spot_prices table is not there yet (run migrations/2026-12-11_spot_prices.sql).\n";
    exit(0);
}
$tariffs = new \App\Energy\TariffStore();
$svc  = new EnergiDataService(null, null, $store, null, $tariffs);
$tz   = new DateTimeZone(PowerPrices::TZ);
$utc  = new DateTimeZone('UTC');
$now  = new DateTimeImmutable('now', $tz);
$back = 30;   // the Plugs planner and statistics look 30 days back: the first run fills them, after that the check below finds them and a run is one query
foreach (array_slice((array) ($_SERVER['argv'] ?? []), 1) as $a) {
    if (preg_match('/^--days-back=(\d{1,3})$/', (string) $a, $m) === 1) {
        $back = max(1, (int) $m[1]);
    }
}
$today  = $now->setTime(0, 0);
$endDay = (int) $now->format('G') >= 12 ? $today->modify('+2 days') : $today->modify('+1 day');   // from noon: through the end of tomorrow; before: through today
$needTo = $endDay->setTimezone($utc)->modify('-15 minutes');                                         // the last slot that must be there

// The tariffs (grid, Energinet, electricity tax) change a few times a year: ask again only when none covers today or the stored copy is over two weeks old.
if ($tariffs->available()) {
    foreach ((new PowerPrices($svc, $area))->tariffSets() as $set) {
        if (!$svc->tariffsStale($set['gln'], $set['codes'])) {
            continue;
        }
        try {
            echo 'Tariffs ' . $set['gln'] . ': saved ' . $svc->refreshTariffs($set['gln'], $set['codes']) . " rows.\n";
        } catch (Throwable $e) {
            echo 'Could not fetch the tariffs ' . $set['gln'] . ': ' . $e->getMessage() . " — will try again next run.\n";
        }
    }
}

$last = $store->lastSlot($area);
$haveHead = $back <= 1 || $store->range($area, $today->modify('-' . $back . ' days')->setTimezone($utc)->format('Y-m-d\TH:i:s'), $today->modify('-' . ($back - 1) . ' days')->setTimezone($utc)->format('Y-m-d\TH:i:s')) !== [];
if ($last !== null && $last >= $needTo->format('Y-m-d\TH:i:s') && $haveHead) {
    echo 'Up to date (latest price slot ' . $last . " UTC).\n";
    exit(0);
}

try {
    $rows = $svc->fetchSpot($area, $today->modify('-' . $back . ' days')->format('Y-m-d\TH:i'), $endDay->format('Y-m-d\TH:i'));
} catch (Throwable $e) {
    echo 'Could not fetch the prices: ' . $e->getMessage() . " — will try again next run.\n";
    exit(0);   // not an error of the job: the next run asks again
}
$saved = $store->save($area, $rows);
$last  = $store->lastSlot($area);
echo 'Saved ' . $saved . ' price slots' . ($last !== null && $last >= $needTo->format('Y-m-d\TH:i:s') ? '; complete.' : "; tomorrow's prices are not published yet — will try again next run.") . "\n";
