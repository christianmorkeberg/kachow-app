<?php

declare(strict_types=1);

/** General consumption statistics of a plug without runs (a coffee machine): per day, when used, uses, standby. No database, no network. */
require __DIR__ . '/../vendor/autoload.php';

use App\Home\PlugStats;

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ✓ ' : '  ✗ ') . $l . ($ok || $d === '' ? '' : "  ($d)") . "\n"; }

$tz  = new DateTimeZone('Europe/Copenhagen');
$now = (new DateTimeImmutable('2026-12-11 12:00', $tz))->getTimestamp();
$t0  = (new DateTimeImmutable('2026-12-01 00:00', $tz))->getTimestamp();

// A coffee machine: 1 W standby, and every day a 3-minute brew at 1000 W at 07:30 and at 13:00 local time. Readings every 55 s (20 s while brewing).
$brews = [];
for ($d = 0; $d <= 10; $d++) {
    foreach (['07:30', '13:00'] as $hm) {
        $brews[] = (new DateTimeImmutable('2026-12-' . sprintf('%02d', 1 + $d) . ' ' . $hm, $tz))->getTimestamp();
    }
}
$readings = [];
for ($t = $t0; $t <= $now; $t += 55) {
    $w = 1.0;
    foreach ($brews as $b) {
        if ($t >= $b && $t < $b + 180) { $w = 1000.0; }
    }
    $readings[] = ['ts' => $t, 'watts' => $w, 'wh' => null];
}
$prices = [];
for ($h = (int) (floor($t0 / 3600) * 3600) - 7200; $h <= $now; $h += 3600) { $prices[$h] = 2.0; }

echo "1) coffee machine\n";
$s = PlugStats::compute($readings, $now, $prices);
$brewsDone = count(array_filter($brews, static fn (int $b): bool => $b < $now));
check('has data, 30 days listed', $s['has_data'] === true && count($s['days']) === 30 && $s['days'][29]['d'] === '2026-12-11', json_encode(array_slice($s, 0, 4)));
check('uses counted: one per brew', $s['uses']['total'] === $brewsDone, $s['uses']['total'] . ' vs ' . $brewsDone);
check('uses per day about 2', $s['uses']['per_day'] > 1.8 && $s['uses']['per_day'] < 2.2, (string) $s['uses']['per_day']);
check('a use is about 0.05 kWh and 0.10 kr', $s['uses']['kwh_each'] > 0.045 && $s['uses']['kwh_each'] < 0.065 && abs($s['uses']['kr_each'] - 2 * $s['uses']['kwh_each']) < 0.005, json_encode($s['uses']));
check('a use lasts about 3 minutes', $s['uses']['minutes'] >= 3 && $s['uses']['minutes'] <= 4, (string) $s['uses']['minutes']);
check('standby about 1 W, about 1.4 kr a month, most of the hours but little of the energy', $s['standby']['watts'] > 0.8 && $s['standby']['watts'] < 1.3 && $s['standby']['month_kr'] > 1.0 && $s['standby']['month_kr'] < 2.0 && $s['standby']['share_pct'] < 40, json_encode($s['standby']));
check('hour of day: 07 and 13 stand out, 03 only has the 1 W standby', $s['hours'][7] > 30 && $s['hours'][13] > 20 && $s['hours'][3] < 2 && count($s['hours']) === 24, json_encode([$s['hours'][7], $s['hours'][13], $s['hours'][3]]));
check('weekdays: seven values, all in use', count($s['weekdays']) === 7 && min($s['weekdays']) > 20, json_encode($s['weekdays']));
check('days before the first reading are empty, today has the morning brew', $s['days'][0]['k'] === 0.0 && $s['days'][29]['k'] > 0.04 && $s['days'][29]['k'] < 0.2, json_encode([$s['days'][0], $s['days'][29]]));
check('month estimate is the per-day average times 30', abs($s['month_kwh'] - $s['per_day_kwh'] * 30) < 0.1 && abs($s['month_kr'] - 2 * $s['month_kwh']) < 0.2, json_encode([$s['month_kwh'], $s['per_day_kwh'], $s['month_kr']]));
check('total is the sum of the days', abs(array_sum(array_column($s['days'], 'k')) - $s['kwh']) < 0.01);

echo "2) without prices, and edge cases\n";
$np = PlugStats::compute($readings, $now, []);
check('no prices: energy stays, every cost is null', $np['kwh'] === $s['kwh'] && $np['kr'] === null && $np['month_kr'] === null && $np['uses']['kr_each'] === null && $np['standby']['month_kr'] === null && $np['days'][29]['c'] === null && $np['prices_ok'] === false);
check('no readings: no data, no error', PlugStats::compute([], $now, $prices)['has_data'] === false);
check('only minutes of readings: no data yet', PlugStats::compute(array_slice($readings, -3), $now, $prices)['has_data'] === false);
$blip = $readings;
foreach ($blip as $i => $r) { if ($r['ts'] >= $t0 + 3600 && $r['ts'] < $t0 + 3600 + 55) { $blip[$i]['watts'] = 20.0; } }
check('a 55-second 20 W blip is not a use', PlugStats::compute($blip, $now, $prices)['uses']['total'] === $s['uses']['total']);
$pricesGap = $prices;
unset($pricesGap[(int) (floor(($now - 3600) / 3600) * 3600)]);
$pg = PlugStats::compute($readings, $now, $pricesGap);
check('one missing hour price: only that day and the totals lose their cost', $pg['kr'] === null && $pg['days'][29]['c'] === null && $pg['days'][28]['c'] !== null);
$counter = [];
$wh = 0.0;
foreach ($readings as $r) { $wh += $r['watts'] * 55 / 3600; $counter[] = ['ts' => $r['ts'], 'watts' => $r['watts'], 'wh' => $wh]; }
$sc = PlugStats::compute($counter, $now, $prices);
check("the plug's own energy counter gives about the same energy", abs($sc['kwh'] - $s['kwh']) < 0.15 * $s['kwh'], $sc['kwh'] . ' vs ' . $s['kwh']);

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail > 0 ? 1 : 0);
