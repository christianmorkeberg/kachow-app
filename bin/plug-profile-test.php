<?php

declare(strict_types=1);

/** Appliance profiles from plug readings: run detection, the average profile, the cost of starting at each hour. Pure; no database. php bin/plug-profile-test.php */

require __DIR__ . '/../vendor/autoload.php';

use App\Home\PlugProfile;

$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$label}\n"; } else { $fail++; echo "  ✗ {$label}" . ($detail !== '' ? "  ({$detail})" : '') . "\n"; }
}

/** Readings one a minute from $t0: $watts for $min minutes. */
function steady(int $t0, int $min, float $watts, ?float $wh0 = null): array
{
    $out = [];
    for ($i = 0; $i <= $min; $i++) {
        $out[] = ['ts' => $t0 + $i * 60, 'watts' => $watts, 'wh' => $wh0 === null ? null : $wh0 + $watts * $i / 60];
    }
    return $out;
}

$t0 = 1_800_000_000;   // a whole hour (divisible by 3600)

// 1) A 60-minute run at 1000 W with standby either side.
$r = array_merge([['ts' => $t0 - 600, 'watts' => 2.0, 'wh' => null]], steady($t0, 60, 1000.0), [['ts' => $t0 + 3660, 'watts' => 2.0, 'wh' => null]]);
$runs = PlugProfile::runs($r);
check('one run found: ~60 min, ~1.0 kWh, peak 1000 W', count($runs) === 1 && abs($runs[0]['minutes'] - 61) <= 1 && abs($runs[0]['kwh'] - 1.0) < 0.05 && $runs[0]['peak'] === 1000.0, json_encode(array_map(fn ($x) => [$x['minutes'], $x['kwh']], $runs)));

// 2) Standby only, a short blip, and an always-on load are not runs.
check('standby (2 W) is no run', PlugProfile::runs(steady($t0, 120, 2.0)) === []);
check('a 5-minute blip is no run', PlugProfile::runs(array_merge(steady($t0, 5, 500.0), [['ts' => $t0 + 400, 'watts' => 0.0, 'wh' => null]])) === []);
check('an always-on load (10 h at 32 W) is no run', PlugProfile::runs(steady($t0, 600, 32.0)) === []);

// 3) A 5-minute pause (heater cycling) stays inside the run; a 20-minute pause splits it in two.
$pause5  = array_merge(steady($t0, 30, 800.0), steady($t0 + 30 * 60 + 300, 30, 800.0));
check('a 5 min dip stays ONE run', count(PlugProfile::runs($pause5)) === 1);
$pause20 = array_merge(steady($t0, 30, 800.0), [['ts' => $t0 + 31 * 60, 'watts' => 1.0, 'wh' => null]], steady($t0 + 31 * 60 + 1200, 30, 800.0));
check('a 20 min pause makes TWO runs', count(PlugProfile::runs($pause20)) === 2);

// 4) Energy from the plug's own counter when it has both ends (here 2 kWh worth of counter for a 1000 W / 60 min run: counter wins).
$withCounter = steady($t0, 60, 1000.0, 5000.0);
$withCounter[60]['wh'] = 7000.0;
$rc = PlugProfile::runs($withCounter);
check('counter energy beats the watts sum', count($rc) === 1 && abs($rc[0]['kwh'] - 2.0) < 0.001, (string) ($rc[0]['kwh'] ?? 'none'));

// 5) A profile: three runs, 60/60/90 min. Typical = median 60; first 30 min at 2000 W, then 500 W.
$mk = static function (int $start, int $min): array {
    $rd = [];
    for ($i = 0; $i <= $min; $i++) { $rd[] = ['ts' => $start + $i * 60, 'watts' => $i < 30 ? 2000.0 : 500.0, 'wh' => null]; }
    $rd[] = ['ts' => $start + ($min + 1) * 60, 'watts' => 0.0, 'wh' => null];
    return $rd;
};
$all = array_merge($mk($t0, 60), $mk($t0 + 86400, 60), $mk($t0 + 2 * 86400, 90));
$runs3 = PlugProfile::runs($all);
check('three runs', count($runs3) === 3);
$prof = PlugProfile::profile($runs3);
check('typical length is the median (61 min)', $prof !== null && $prof['typical_min'] >= 60 && $prof['typical_min'] <= 62, (string) ($prof['typical_min'] ?? 'null'));
$c = $prof['curve'];
check('curve: high at the start (~2000 W), low later (~500 W)', $c[0]['w'] > 1900 && end($c)['w'] < 600, json_encode([$c[0]['w'], end($c)['w']]));
check('curve is bucketed to at most ~80 points', count($c) <= 82 && count($c) >= 40);

// 6) Cost by start hour: cheap hours at +3h. Profile of ~1 kWh over 61 min.
$base = $t0;
$prices = [];
for ($h = 0; $h < 48; $h++) { $prices[$base + $h * 3600] = ($h >= 3 && $h <= 5) ? 1.0 : 3.0; }
$starts = [$base + 600];
for ($h = 1; $h <= 8; $h++) { $starts[] = $base + $h * 3600; }
$costs = PlugProfile::startCosts($prof, $prices, $starts);
$byTs = [];
foreach ($costs as $x) { $byTs[$x['ts']] = $x['cost']; }
check('starting at a cheap hour costs a third of the dear one', isset($byTs[$base + 3 * 3600], $byTs[$base + 1 * 3600]) && $byTs[$base + 3 * 3600] < $byTs[$base + 1 * 3600] / 2.5, json_encode($byTs));
check('a start whose run reaches an unpriced hour is left out', PlugProfile::startCosts($prof, [$base => 2.0], [$base]) === [] || count(PlugProfile::startCosts($prof, [$base => 2.0], [$base + 3000])) === 0);

// 7) The card: cheapest start, saving vs now, no runs = plug left out, no prices = no costs.
$plugs = [['plug' => 'p1', 'label' => 'Dryer'], ['plug' => 'p2', 'label' => 'Freezer']];
$card = PlugProfile::card($plugs, ['p1' => $all, 'p2' => steady($t0, 600, 32.0)], $prices, $base + 600, 30);
check('card: only the dryer (freezer has no runs)', count($card['plugs']) === 1 && $card['plugs'][0]['label'] === 'Dryer' && $card['plugs'][0]['runs'] === 3);
$d = $card['plugs'][0]['programmes'][0];
check('three runs stay ONE programme (fewer than 4 to split)', count($card['plugs'][0]['programmes']) === 1 && $d['label'] === 'All runs');
check('card: best start is in the cheap window, with a saving', $d['best'] !== null && $d['best']['cost'] < $d['now_cost'] && $d['best']['saving_pct'] > 50 && $d['best']['ts'] >= $base + 3 * 3600 && $d['best']['ts'] <= $base + 5 * 3600, json_encode($d['best']));
check('card: cost curve on a 15 min grid starting at now', $d['cost_curve'][0][0] === $base + 600 && $d['cost_curve'][1][0] === $base + 900 && $d['cost_curve'][2][0] === $base + 1800);
$np = PlugProfile::card($plugs, ['p1' => $all], [], $base, 30);
check('no prices: profile still there, no costs', $np['prices_ok'] === false && $np['plugs'][0]['programmes'][0]['now_cost'] === null && $np['plugs'][0]['programmes'][0]['cost_curve'] === [] && $np['plugs'][0]['programmes'][0]['curve'] !== []);

// 7b) The forecast: published prices stop at +6 h; the hours after are cheap only in the FORECAST, so the cheapest start moves there and is flagged.
$pubOnly = []; foreach ($prices as $ts => $p) { if ($ts < $base + 6 * 3600) { $pubOnly[$ts] = 2.0; } }
$fcMap = []; for ($h = 6; $h < 20; $h++) { $fcMap[$base + $h * 3600] = ($h >= 10 && $h <= 12) ? 0.5 : 2.0; }
$withFc = PlugProfile::card($plugs, ['p1' => $all], $pubOnly, $base + 600, 30, null, [], 'Europe/Copenhagen', [], $fcMap);
$noFc   = PlugProfile::card($plugs, ['p1' => $all], $pubOnly, $base + 600, 30);
$dF = $withFc['plugs'][0]['programmes'][0]; $dN = $noFc['plugs'][0]['programmes'][0];
check('without a forecast the best start is among the published hours and not flagged', $dN['best'] !== null && $dN['best']['ts'] < $base + 6 * 3600 && !isset($dN['best']['fc']));
check('with a forecast the cheapest start is in the cheap forecast hours (10:00–12:00 after base), cheaper than before, flagged fc', $dF['best'] !== null && $dF['best']['ts'] >= $base + 10 * 3600 && $dF['best']['ts'] <= $base + 12 * 3600
    && ($dF['best']['fc'] ?? false) === true && $dF['best']['cost'] < $dN['best']['cost'], json_encode($dF['best']));
check('the cost curve reaches into the forecast; the card\'s published price line does NOT contain forecast hours; now-cost is unchanged', end($dF['cost_curve'])[0] > $base + 6 * 3600 && max(array_column($withFc['price_hours'], 0)) < $base + 6 * 3600 && $dF['now_cost'] === $dN['now_cost']);
$planF = PlugProfile::card($plugs, ['p1' => $all], $pubOnly, $base + 600, 30, $base + 14 * 3600, [], 'Europe/Copenhagen', [], $fcMap)['plugs'][0]['programmes'][0]['plan']['start'];
check('a deadline plan can also use the forecast, flagged', $planF !== null && ($planF['fc'] ?? false) === true && $planF['ts'] >= $base + 10 * 3600, json_encode($planF));
check('a forecast hour that is also published is ignored (the published price wins)', PlugProfile::card($plugs, ['p1' => $all], $pubOnly, $base + 600, 30, null, [], 'Europe/Copenhagen', [], [$base => 0.01])['plugs'][0]['programmes'][0]['now_cost'] === $dN['now_cost']);

// 7c) A forecast past the chart end only prices the tail of a run: no start time after tomorrow midnight (Danish), but the last starts before it are there.
$limitTs = (new DateTimeImmutable('@' . ($base + 600)))->setTimezone(new DateTimeZone('Europe/Copenhagen'))->modify('midnight +2 days')->getTimestamp();
$fcLong = []; for ($h = 6; $h < 80; $h++) { $fcLong[$base + $h * 3600] = 2.0; }
$long = PlugProfile::card($plugs, ['p1' => $all], $pubOnly, $base + 600, 30, null, [], 'Europe/Copenhagen', [], $fcLong)['plugs'][0]['programmes'][0]['cost_curve'];
check('no start at or after the chart end, and the last start is within one quarter of it minus nothing priced past the forecast', $long !== [] && end($long)[0] < $limitTs && end($long)[0] >= $limitTs - 900 * 2, (string) (end($long)[0] - $limitTs));

// 8) Planning with a deadline: cheap hours are +3..+5 h; the run takes ~61 min.
$costsAll = PlugProfile::costCurve($prof, $prices, $base + 600);
$runSec = $prof['typical_min'] * 60;
$free = PlugProfile::bestStart($costsAll, $runSec);
check('no deadline: cheapest start is inside the cheap window (03:00..05:00 after base)', $free !== null && $free['ts'] >= $base + 3 * 3600 && $free['ts'] <= $base + 5 * 3600);
$dl = PlugProfile::bestStart($costsAll, $runSec, $base + 2 * 3600 + 1800);
check('a deadline before the cheap window: the best start still ends by it', $dl !== null && $dl['ts'] + $runSec <= $base + 2 * 3600 + 1800 && $dl['cost'] >= $free['cost']);
check('a deadline too soon for any start: null', PlugProfile::bestStart($costsAll, $runSec, $base + 700) === null);
$cardDl = PlugProfile::card($plugs, ['p1' => $all], $prices, $base + 600, 30, $base + 8 * 3600);
check('card with finish_by carries a plan with a start before the deadline', $cardDl['plugs'][0]['programmes'][0]['plan']['start'] !== null && $cardDl['plugs'][0]['programmes'][0]['plan']['start']['ts'] + $runSec <= $base + 8 * 3600);

// 9) Programmes: long (90 min, 2 kWh-ish) and short (30 min) runs split once there are enough runs; singletons pool as "Other runs".
$mk2 = static function (int $start, int $min, float $w): array {
    $rd = [];
    for ($i = 0; $i <= $min; $i++) { $rd[] = ['ts' => $start + $i * 60, 'watts' => $w, 'wh' => null]; }
    $rd[] = ['ts' => $start + ($min + 1) * 60, 'watts' => 0.0, 'wh' => null];
    return $rd;
};
$mixed = [];
foreach ([[0, 90], [1, 30], [2, 91], [3, 31], [4, 89], [5, 30]] as [$d0, $m]) { $mixed = array_merge($mixed, $mk2($t0 + $d0 * 86400, $m, 1000.0)); }
$mruns = PlugProfile::runs($mixed);
$groups = PlugProfile::programmes($mruns);
check('six runs of two lengths: two programmes of 3', count($groups) === 2 && count($groups[0]['runs']) === 3 && count($groups[1]['runs']) === 3 && !$groups[0]['other'], json_encode(array_map(static fn ($g) => count($g['runs']), $groups)));
$mixed2 = array_merge($mixed, $mk2($t0 + 6 * 86400, 200, 1000.0));
$g2 = PlugProfile::programmes(PlugProfile::runs($mixed2));
check('a lone odd run pools as Other runs', count($g2) === 3 && $g2[count($g2) - 1]['other'] === true && count($g2[count($g2) - 1]['runs']) === 1);
check('two runs are never split', count(PlugProfile::programmes(PlugProfile::runs(array_merge($mk2($t0, 90, 1000.0), $mk2($t0 + 86400, 30, 1000.0))))) === 1);
$ps = PlugProfile::plugProgrammes($mruns, [], $prices, $base, null);
check('programmes are labelled Programme 1 / 2, longest-energy first or by size', count($ps) === 2 && $ps[0]['label'] === 'Programme 1' && $ps[1]['label'] === 'Programme 2');
$longMin = max($ps[0]['typical_min'], $ps[1]['typical_min']);
$saved = [['name' => 'Cotton', 'minutes' => $longMin, 'kwh' => $ps[0]['typical_min'] === $longMin ? $ps[0]['kwh_median'] : $ps[1]['kwh_median']]];
$ps2 = PlugProfile::plugProgrammes($mruns, $saved, $prices, $base, null);
$named = array_values(array_filter($ps2, static fn ($g) => $g['name'] === 'Cotton'));
check('a saved name sticks to the matching programme only', count($named) === 1 && $named[0]['typical_min'] === $longMin && count(array_filter($ps2, static fn ($g) => $g['name'] !== null)) === 1);
check('savedName: no match when far away', PlugProfile::savedName(['minutes' => 10, 'kwh' => 0.1], $saved, []) === null);
check('savedName: a name is given out once', PlugProfile::savedName(['minutes' => $longMin, 'kwh' => $saved[0]['kwh']], $saved, [0]) === null);

// 10) The card carries the known hourly prices (from the current hour) for the price line.
$ph = $card['price_hours'];
check('price_hours: hourly, from the current hour, in order, as [ts, kr/kWh]', count($ph) === 48 && $ph[0][0] === $base && $ph[1][0] === $base + 3600 && $ph[3][1] === 1.0, json_encode(array_slice($ph, 0, 4)));
check('price_hours is empty without prices', PlugProfile::card($plugs, ['p1' => $all], [], $base, 30)['price_hours'] === []);
// 11) Past costs, missed savings, habits, monthly figures.
$p4 = [];
for ($h = 0; $h < 24 * 5; $h++) { $p4[$t0 + $h * 3600] = (($h % 24) >= 3 && ($h % 24) <= 5) ? 1.0 : 3.0; }
$r0 = $runs3[0];
$c0 = PlugProfile::runCostAt($r0, $r0['start'], $p4);
check('runCostAt: a ~61 min run (2000 W then 500 W) at 3 kr/kWh', $c0 !== null && abs($c0 - ($r0['kwh'] * 3.0)) < 0.05, json_encode([$c0, $r0['kwh']]));
check('runCostAt: null when an hour has no price', PlugProfile::runCostAt($r0, $r0['start'], [$t0 => 3.0]) === null);
$ms = PlugProfile::missedSavings($runs3, $p4);
check('missedSavings: delaying into the cheap hours would have saved most of it', $ms !== null && $ms['n'] === 3 && $ms['kr'] > 0 && $ms['pct'] > 40, json_encode($ms));
check('missedSavings: none without prices', PlugProfile::missedSavings($runs3, []) === null);
$hb = PlugProfile::habits($runs3);
check('habits: three starts in one hour, on three weekdays', array_sum($hb['hours']) === 3 && max($hb['hours']) === 3 && array_sum($hb['days']) === 3 && max($hb['days']) === 1, json_encode($hb));
$cardP = PlugProfile::card($plugs, ['p1' => $all, 'p2' => steady($t0, 600, 32.0)], $p4, $base + 600, 30);
$pr = $cardP['plugs'][0]['period'];
check('period: energy, cost, per-month figures and share', abs($pr['kwh'] - array_sum(array_column($runs3, 'kwh'))) < 0.01 && $pr['kr'] > 0 && abs($pr['per_month_kwh'] - $pr['kwh']) < 0.06 && $pr['share_pct'] === 100, json_encode($pr));
$g0 = $cardP['plugs'][0]['programmes'][0];
check('programme: cost stats, missed, habits and costs on recent runs', $g0['cost_stats']['n'] === 3 && $g0['missed']['kr'] > 0 && $g0['recent'][0]['cost'] !== null && array_sum($g0['habits']['hours']) === 3, json_encode([$g0['cost_stats'], $g0['missed']]));
$rc0 = $g0['recent'][0]['curve'] ?? null;
check('recent runs carry their own curve on the programme buckets', is_array($rc0) && count($rc0) >= count($g0['curve']), json_encode($rc0));
check('runCurve: mean per bucket, short last bucket averaged', PlugProfile::runCurve(['w' => [10, 20, 30, 40, 50]], 2) === [15.0, 35.0, 50.0], json_encode(PlugProfile::runCurve(['w' => [10, 20, 30, 40, 50]], 2)));
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
