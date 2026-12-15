<?php

declare(strict_types=1);

/** "That run was Cotton 30": the label_run tool, the stored label and how a labelled run forms its own programme. In-memory SQLite, no network. */
require __DIR__ . '/../vendor/autoload.php';

use App\Home\PlugPower;
use App\Home\PlugProfile;
use App\Tools\LabelRun;

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ✓ ' : '  ✗ ') . $l . ($ok || $d === '' ? '' : "  ($d)") . "\n"; }

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('CREATE TABLE plug_readings (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, plug TEXT, recorded_at TEXT, watts REAL, total_wh REAL, is_on INT, voltage REAL)');
$db->exec('CREATE TABLE plug_labels (user_id INT, plug TEXT, label TEXT)');
$db->exec('CREATE TABLE plug_programmes (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, plug TEXT, name TEXT, minutes INT, kwh REAL)');
$db->exec('CREATE TABLE plug_run_labels (user_id INT, plug TEXT, run_start TEXT, name TEXT, PRIMARY KEY (user_id, plug, run_start))');
$plugs = new PlugPower($db);
$zone  = new DateTimeZone('Europe/Copenhagen');
$ts    = static fn (string $local): int => (new DateTimeImmutable($local, $zone))->getTimestamp();

// A washing machine: runs of 2 h at 03:30 on 8 Dec (1500 W), 03:30 on 10 Dec (600 W, the cooler programme) and 13:30 on 11 Dec (1500 W); a 1 W standby reading each 10 minutes in between.
// Later a fourth run at 600 W on 9 Dec 12:00 is added: it looks like the 10 Dec one.
$ins = $db->prepare('INSERT INTO plug_readings (user_id, plug, recorded_at, watts) VALUES (1, ?, ?, ?)');
$runStarts = [$ts('2026-12-08 03:30'), $ts('2026-12-10 03:30'), $ts('2026-12-11 13:30')];
$watts = [1500.0, 600.0, 1500.0];
for ($t = $ts('2026-12-08 00:00'); $t <= $ts('2026-12-11 18:00'); $t += 60) {
    $w = 1.0;
    foreach ($runStarts as $i => $s) { if ($t >= $s && $t < $s + 7200) { $w = $watts[$i]; } }
    if ($w > 1.0 || $t % 600 === 0) { $ins->execute(['wash-aaaa', gmdate('Y-m-d H:i:s', $t), $w]); }
}
$db->exec("INSERT INTO plug_labels VALUES (1, 'wash-aaaa', 'Washer')");
$tool = new LabelRun($plugs);
$now  = $ts('2026-12-12 09:00');

echo "1) before any label\n";
$runs = PlugProfile::runs($plugs->readings(1, 'wash-aaaa', $now - 90 * 86400, $now));
check('three runs seen, one programme', count($runs) === 3 && count(PlugProfile::plugProgrammes($runs, [], [], $now, null)) === 1);

echo "2) the user says the run in the night of 10 Dec was Cotton 30\n";
$r = $tool->execute(['plug' => 'washer', 'programme' => 'Cotton 30', 'when' => '2026-12-10 01:00'], 1);   // 2.5 h before the start, nothing running or just finished
check('a time far from any run matches nothing, and lists the recent runs', ($r['labelled'] ?? true) === false && str_contains((string) $r['error'], 'Recent runs'), json_encode($r));
$r = $tool->execute(['plug' => 'washer', 'programme' => 'Cotton 30', 'when' => '2026-12-10 03:00'], 1);   // half an hour before it started
check('a time a little before a run starts matches that run (the nearest start within 90 min)', ($r['labelled'] ?? false) === true && str_contains($r['run']['started'], '10 Dec 03:30'), json_encode($r));
$r = $tool->execute(['plug' => 'washer', 'programme' => 'Cotton 30', 'when' => '2026-12-10 04:00'], 1);   // while it was running
check('a time inside the run matches it', ($r['labelled'] ?? false) === true && str_contains($r['run']['started'], '10 Dec 03:30'), json_encode($r));
$lab = $plugs->runLabels(1)['wash-aaaa'] ?? [];
check('the label is stored against the run start', ($lab[$runStarts[1]] ?? null) === 'Cotton 30', json_encode($lab));

echo "3) the labelled run is its own programme\n";
$ps = PlugProfile::plugProgrammes($runs, $plugs->programmeNames(1)['wash-aaaa'] ?? [], [], $now, null, 'Europe/Copenhagen', $lab);
$names = array_column($ps, 'label');
check('two programmes: Cotton 30 with 1 run, and the other two runs', count($ps) === 2 && in_array('Cotton 30', $names, true), json_encode($names));
$c30 = array_values(array_filter($ps, static fn (array $g): bool => $g['label'] === 'Cotton 30'))[0] ?? null;
check('Cotton 30 has exactly the one run, the other programme the two 1500 W runs', $c30 !== null && $c30['runs'] === 1 && array_sum(array_column(array_filter($ps, static fn (array $g): bool => $g['label'] !== 'Cotton 30'), 'runs')) === 2);
check('an existing saved name is not touched by labelling', ($plugs->programmeNames(1)['wash-aaaa'] ?? []) === []);
$run4 = $runs;
$run4[] = ['start' => $ts('2026-12-09 12:00'), 'end' => $ts('2026-12-09 14:00'), 'minutes' => 120, 'kwh' => 1.2, 'peak' => 600.0, 'w' => array_fill(0, 120, 600.0)];
usort($run4, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
$ps4 = PlugProfile::plugProgrammes($run4, [], [], $now, null, 'Europe/Copenhagen', $lab);
$c4 = array_values(array_filter($ps4, static fn (array $g): bool => $g['label'] === 'Cotton 30'))[0] ?? null;
check('a later unnamed run that looks the same joins Cotton 30 (2 runs), the 1500 W ones stay apart', $c4 !== null && $c4['runs'] === 2 && count($ps4) === 2, json_encode(array_map(static fn (array $g): array => [$g['label'], $g['runs']], $ps4)));

echo "4) other ways to point at a run\n";
$r = $tool->execute(['plug' => 'washer', 'programme' => 'Cotton 60', 'when' => '2026-12-11'], 1);   // a date with one run
check('a date with one run matches it', ($r['labelled'] ?? false) === true && str_contains($r['run']['started'], '11 Dec 13:30'), json_encode($r));
$r = $tool->execute(['plug' => 'washer', 'programme' => 'Eco'], 1);                                  // no time: the latest run
check('no time = the latest run, relabelled', ($r['labelled'] ?? false) === true && str_contains($r['run']['started'], '11 Dec 13:30') && ($plugs->runLabels(1)['wash-aaaa'][$runStarts[2]] ?? '') === 'Eco');
$r = $tool->execute(['plug' => 'washer', 'programme' => 'x', 'when' => '2026-12-09'], 1);            // a day without a run
check('a day without a run says so and lists the runs', ($r['labelled'] ?? true) === false && str_contains((string) $r['error'], 'Recent runs'));
$r = $tool->execute(['plug' => 'nothing', 'programme' => 'x'], 1);
check('an unknown plug is refused', ($r['labelled'] ?? true) === false);
$tool->execute(['plug' => 'washer', 'programme' => '', 'when' => '2026-12-10 04:00'], 1);
check('an empty programme removes the label', !isset($plugs->runLabels(1)['wash-aaaa'][$runStarts[1]]));
check('without the table: a clear error, no crash', ($t2 = (new LabelRun(new PlugPower(new PDO('sqlite::memory:'))))->execute(['plug' => 'x', 'programme' => 'y'], 1)) && ($t2['labelled'] ?? true) === false);

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail > 0 ? 1 : 0);
