<?php

declare(strict_types=1);

/** Smart-plug power: readings, energy per hour/day, cost, naming, script. In-memory SQLite. php -d extension=pdo_sqlite bin/plug-power-test.php */

require __DIR__ . '/../vendor/autoload.php';

use App\Home\PlugPower;
use App\Home\PlugScript;

$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$label}\n"; } else { $fail++; echo "  ✗ {$label}" . ($detail !== '' ? "  ({$detail})" : '') . "\n"; }
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pp = new PlugPower($db);
check('before the migration: unavailable, record says so, card shows setup hint', !$pp->available() && $pp->record(1, 'plug-aaaa', 10, null, true, null)['ok'] === false && $pp->card(1)['setup'] === 'no_tables');
$db->exec('CREATE TABLE plug_readings (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, plug TEXT, recorded_at TEXT, watts REAL, total_wh REAL, is_on INT, voltage REAL)');
$db->exec('CREATE TABLE plug_labels (user_id INT, plug TEXT, label TEXT, PRIMARY KEY (user_id, plug))');
check('after: available, no plugs yet -> setup hint no_plugs', $pp->available() && $pp->card(1)['setup'] === 'no_plugs');

check('bad id / implausible watts refused', !$pp->record(1, 'a b', 10, null, null, null)['ok'] && !$pp->record(1, 'plug-aaaa', 99999, null, null, null)['ok'] && !$pp->record(1, 'plug-aaaa', -1, null, null, null)['ok']);

// "Now" = 2026-11-20 12:00 Copenhagen = 11:00 UTC. Plug A: counter readings every 30 min from 08:00 local (07:00 UTC): 100 W steady => 50 Wh per half hour.
$now = new DateTimeImmutable('2026-11-20 11:00:00', new DateTimeZone('UTC'));
$t0  = (new DateTimeImmutable('2026-11-20 07:00:00', new DateTimeZone('UTC')))->getTimestamp();
for ($i = 0; $i <= 8; $i++) {
    $pp->record(1, 'plug-aaaa', 100, 5000 + 50 * $i, true, 230.1, $t0 + 1800 * $i);   // 07:00..11:00 UTC
}
// Plug B: no counter, readings 30 min apart then a 2 h silence: every step counts at most 15 min of its reading (a reading only vouches for 15 minutes).
$pp->record(1, 'plug-bbbb', 200, null, true, null, $t0);
$pp->record(1, 'plug-bbbb', 200, null, true, null, $t0 + 1800);
$pp->record(1, 'plug-bbbb', 200, null, true, null, $t0 + 1800 + 7200);
// Steady reports every 10 s are not all kept: one row a minute, but a real change is kept at once.
$base = (new DateTimeImmutable('2026-11-20 06:00:00', new DateTimeZone('UTC')))->getTimestamp();
$kept = 0;
for ($i = 0; $i < 18; $i++) { if (($pp->record(1, 'plug-eeee', 100 + ($i % 2), 1000 + $i, true, null, $base + 10 * $i)['kept'] ?? true) !== false) { $kept++; } }
check('18 steady reports over 3 min keep 3 rows (at 0, 60 and 120 s)', $kept === 3 && (int) $db->query("SELECT COUNT(*) FROM plug_readings WHERE plug = 'plug-eeee'")->fetchColumn() === 3, (string) $kept);
check('a jump in power is kept at once', ($pp->record(1, 'plug-eeee', 900, 1100, true, null, $base + 10 * 18 + 5)['kept'] ?? true) !== false);
check('switching off is kept at once', ($pp->record(1, 'plug-eeee', 0, 1101, false, null, $base + 10 * 18 + 10)['kept'] ?? true) !== false);
$db->exec("DELETE FROM plug_readings WHERE plug = 'plug-eeee'");

// Another user's plug never shows.
$pp->record(2, 'plug-cccc', 500, null, true, null, $t0);

$card = $pp->card(1, 'today', null, $now);
$byId = [];
foreach ($card['plugs'] as $p) { $byId[$p['plug']] = $p; }
check('two plugs for user 1 only', count($card['plugs']) === 2 && isset($byId['plug-aaaa'], $byId['plug-bbbb']) && !isset($byId['plug-cccc']));
check('plug A from its energy counter: 8 steps x 50 Wh = 0.400 kWh', abs($byId['plug-aaaa']['kwh'] - 0.4) < 0.001, (string) $byId['plug-aaaa']['kwh']);
// B: 30 min x 200 W = 0.1 kWh, then the gap step (7200 s) counts at most 900 s x 200 W = 0.05 kWh
check('plug B from watts: two steps, each capped at 15 min = 2 x 0.050 = 0.100 kWh', abs($byId['plug-bbbb']['kwh'] - 0.1) < 0.001, (string) $byId['plug-bbbb']['kwh']);
check('total adds the plugs; biggest user first', abs($card['total_kwh'] - 0.5) < 0.002 && $card['plugs'][0]['plug'] === 'plug-aaaa');
check('24 hourly bars for a day; the energy sits in hours 8..11 local (07..10 UTC + 1)', count($byId['plug-aaaa']['bars']) === 24
    && abs(array_sum(array_column($byId['plug-aaaa']['bars'], 'k')) - 0.4) < 0.002 && $byId['plug-aaaa']['bars'][8]['k'] > 0 && $byId['plug-aaaa']['bars'][3]['k'] == 0);
check('cost is null without prices', $byId['plug-aaaa']['cost'] === null && $card['total_cost'] === null);

$flat = static function (DateTimeImmutable $f, DateTimeImmutable $t): array {
    $m = [];
    for ($ts = $f->getTimestamp() - 7200; $ts <= $t->getTimestamp(); $ts += 3600) { $m[(int) (floor($ts / 3600) * 3600)] = 2.0; }
    return $m;
};
$c2 = $pp->card(1, 'today', $flat, $now);
check('with a flat 2 kr/kWh: A costs 0.80', abs($c2['plugs'][0]['cost'] - 0.8) < 0.01 && abs($c2['total_cost'] - 1.0) < 0.02, json_encode([$c2['plugs'][0]['cost'], $c2['total_cost']]));
$none = static fn (): array => [];
check('empty price map = cost unknown, not zero', $pp->card(1, 'today', $none, $now)['total_cost'] === null);
$part = static function (DateTimeImmutable $f, DateTimeImmutable $t): array { return [(int) (floor($f->getTimestamp() / 3600) * 3600) => 1.0]; };
check('prices missing for some hours = that plug\'s cost is null (never silently low)', $pp->card(1, 'today', $part, $now)['plugs'][0]['cost'] === null);

// A counter reset (plug restarted: counter goes back to 0) falls back to watts for that step.
$pp->record(1, 'plug-dddd', 100, 900, true, null, $t0);
$pp->record(1, 'plug-dddd', 100, 950, true, null, $t0 + 1800);
$pp->record(1, 'plug-dddd', 100, 10, true, null, $t0 + 3600);
$d = null;
foreach ($pp->card(1, 'today', null, $now)['plugs'] as $p) { if ($p['plug'] === 'plug-dddd') { $d = $p; } }
check('counter reset: 0.050 (counter) + 0.025 (100 W for the 15 min a reading vouches for) = 0.075 kWh', $d !== null && abs($d['kwh'] - 0.075) < 0.001, (string) ($d['kwh'] ?? 'null'));

// Week view: daily bars.
$w = $pp->card(1, 'week', null, $now);
check('week = 7 daily bars; today holds the energy', count($w['plugs'][0]['bars']) === 7 && $w['plugs'][0]['bars'][6]['k'] > 0 && $w['bucket'] === 'day');

// Names.
check('default name Plug <end of id>', $pp->plugs(1)[0]['label'] === 'Plug aaaa' && !$pp->plugs(1)[0]['named']);
check('rename + match by name / end of id', $pp->rename(1, 'plug-aaaa', 'Dryer') && PlugPower::match($pp->plugs(1), 'dryer') === 'plug-aaaa' && PlugPower::match($pp->plugs(1), 'bbbb') === 'plug-bbbb' && PlugPower::match($pp->plugs(1), 'plug') === null);
check('rename again updates (no duplicate row); empty clears', $pp->rename(1, 'plug-aaaa', 'Tumble dryer') && (int) $db->query('SELECT COUNT(*) FROM plug_labels')->fetchColumn() === 1 && $pp->rename(1, 'plug-aaaa', '') && !$pp->plugs(1)[0]['named']);

// The latest reading is what "now" shows.
$a = null;
foreach ($pp->plugs(1) as $p) { if ($p['plug'] === 'plug-aaaa') { $a = $p; } }
check('latest watts + on state', $a !== null && $a['watts'] === 100.0 && $a['on'] === true && $a['voltage'] === 230.1);

// The script: reads the meter, names itself by device id, no arrow functions / template strings.
$js = PlugScript::code('https://example.com/', 'TOKEN123');
check('script carries the hook url + token and reads the switch status', str_contains($js, 'https://example.com/api/plug-hook.php?t=TOKEN123') && str_contains($js, 'Shelly.call("Shelly.GetStatus"') && str_contains($js, 'getDeviceInfo().id'));
check('script is mJS-safe (no =>, no backticks) and uses Shelly.call for HTTP', !str_contains($js, '=>') && !str_contains($js, '`') && str_contains($js, 'Shelly.call("HTTP.GET"') && !str_contains($js, ' HTTP.GET('));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
