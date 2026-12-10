<?php

declare(strict_types=1);

/**
 * Workplace groups (DTU, DTU Risø, DTU Lyngby → DTU) and the hours card's plan (worked / expected by today / planned per workplace), from a schedule or the work
 * calendar at 7.5 h a day. In-memory SQLite, no network:  php -d extension=php_pdo_sqlite bin/work-plan-test.php
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Data\UserSettings;
use App\Data\WorkEvents;
use App\Data\WorkSchedule;
use App\Support\LocalTime;
use App\Support\WorkPlaceGroups;
use App\Support\WorkPlan;

$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$label}\n"; } else { $fail++; echo "  ✗ {$label}" . ($detail !== '' ? "  ({$detail})" : '') . "\n"; }
}

// ---- WorkPlaceGroups (pure)
$raw = "DTU=DTU Risø, DTU Lyngby\nHome=Remote";
$map = WorkPlaceGroups::map($raw);
check('member maps to its group', WorkPlaceGroups::canon($map, 'DTU Risø') === 'DTU' && WorkPlaceGroups::canon($map, 'dtu lyngby') === 'DTU');
check('the group maps to itself; unknown labels stay', WorkPlaceGroups::canon($map, 'DTU') === 'DTU' && WorkPlaceGroups::canon($map, 'Cafe') === 'Cafe' && WorkPlaceGroups::canon($map, null) === null);
$g = WorkPlaceGroups::groups($raw);
check('two groups parsed', count($g) === 2 && $g[0]['members'] === ['DTU Risø', 'DTU Lyngby']);
$set = WorkPlaceGroups::set($raw, 'Home', ['Remote', 'DTU Lyngby']);
check('a member moves between groups', !str_contains($set, 'DTU Lyngby') || preg_match('/^DTU=DTU Risø$/m', $set) === 1);
check('empty members removes the group', !str_contains(WorkPlaceGroups::set($raw, 'Home', []), 'Home='));

// ---- calendar work days → plan (pure)
$events = [
    ['summary' => 'DTU', 'start' => '2026-12-01', 'end' => '2026-12-02', 'allDay' => true, 'calendar' => 'Arbejde'],
    ['summary' => 'DTU Risø møde', 'start' => '2026-12-02T08:00:00+01:00', 'end' => '2026-12-02T16:00:00+01:00', 'allDay' => false, 'calendar' => 'Arbejde'],
    ['summary' => 'DTU', 'start' => '2026-12-03', 'end' => '2026-12-05', 'allDay' => true, 'calendar' => 'Arbejde'],   // 3rd + 4th
    ['summary' => 'Dentist', 'start' => '2026-12-07', 'end' => '2026-12-08', 'allDay' => true, 'calendar' => 'Arbejde'],  // not a workplace
    ['summary' => 'DTU', 'start' => '2026-12-08', 'end' => '2026-12-09', 'allDay' => true, 'calendar' => 'Private'],     // other calendar
];
$days = WorkPlan::workdays($events, ['DTU', 'Cafe'], 'Arbejde', '', $map);
check('days per workplace from the work calendar only', ($days['DTU'] ?? []) === ['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04'] && !isset($days['Cafe']), json_encode($days));
$plan = WorkPlan::fromCalendar($days, ['DTU' => 20 * 60], '2026-12-01', '2026-12-31');
check('no target: planned = calendar days × 7.5 h, nothing to be behind on', $plan[0]['planned'] === 4 * 450 && $plan[0]['target'] === null && $plan[0]['balance'] === null && $plan[0]['projected'] === null && $plan[0]['worked'] === 1200, json_encode($plan));
check('days outside the period do not count', WorkPlan::fromCalendar($days, [], '2026-12-02', '2026-12-02')[0]['planned'] === 450);
check('a workplace with no days gets no plan', WorkPlan::fromCalendar([], ['Cafe' => 60], '2026-12-01', '2026-12-31') === []);
$e = WorkPlan::entry('X', 'schedule', 6000, 5800, 3000, 2500, 100);
check('entry: balance now = worked + credited − expected; projected = planned − target', $e['balance'] === -400 && $e['projected'] === -200 && $e['projected_label'] === '−3h 20m', json_encode($e));

// ---- grouping through the data layer + schedule plan (sqlite)
if (!extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "pdo_sqlite not loaded — skipping the data layer part\n");
echo "\n{$pass} passed, {$fail} failed\n";
    exit($fail > 0 ? 1 : 0);
}
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('CREATE TABLE work_events (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, kind TEXT, occurred_at TEXT, location TEXT, source TEXT DEFAULT "manual", note TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE work_schedule (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, effective_from TEXT, place TEXT, hours TEXT, note TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE work_absences (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, absence_date TEXT, kind TEXT, hours REAL, place TEXT, note TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE user_settings (user_id INT, setting_key TEXT, setting_value TEXT, PRIMARY KEY (user_id, setting_key))');
$events = new WorkEvents($db);
$ws     = new WorkSchedule($db, $events);
$us     = new UserSettings($db);
$ins    = $db->prepare('INSERT INTO work_events (user_id, kind, occurred_at, location) VALUES (1, ?, ?, ?)');
$punch  = static function (string $day, string $from, string $to, string $place) use ($ins): void {
    $ins->execute(['in', LocalTime::toUtc("$day $from"), $place]);
    $ins->execute(['out', LocalTime::toUtc("$day $to"), $place]);
};
$punch('2026-12-01', '08:00', '16:00', 'DTU Risø');      // 8 h
$punch('2026-12-02', '08:00', '12:00', 'DTU Lyngby');    // 4 h
$punch('2026-12-02', '13:00', '14:00', 'Cafe');          // 1 h

$sum = $events->summary(1, 'today', '2026-12-01', null, '2026-12-31')['card'];
check('without groups the places are separate', ($sum['multi_place'] ?? false) === true && count($sum['places'] ?? []) === 3, json_encode($sum['places'] ?? null));
$db->prepare('INSERT INTO user_settings (user_id, setting_key, setting_value) VALUES (1, ?, ?)')->execute(['work_place_groups', $raw]);   // UserSettings::set is MySQL-only SQL
$events = new WorkEvents($db);
$ws     = new WorkSchedule($db, $events);
$sum    = $events->summary(1, 'today', '2026-12-01', null, '2026-12-31')['card'];
$byName = [];
foreach ($sum['places'] ?? [] as $p) { $byName[$p['place']] = $p['minutes']; }
check('with the group DTU Risø + DTU Lyngby are one workplace', ($byName['DTU'] ?? 0) === 720 && ($byName['Cafe'] ?? 0) === 60 && count($byName) === 2, json_encode($byName));
$sumOne = $events->summary(1, 'today', '2026-12-01', 'DTU', '2026-12-31')['card'];
check('filtering by the group name finds all its places', ($sumOne['total_minutes'] ?? 0) === 720, json_encode($sumOne['total_minutes'] ?? null));
check('known places are grouped', $events->knownPlaces(1) === ['DTU', 'Cafe'] || $events->knownPlaces(1) === ['Cafe', 'DTU'], json_encode($events->knownPlaces(1)));

// A schedule for DTU: 7.5 h Mon–Fri from 1 Dec; Thu 24 and Fri 25 Dec are days off (credited in advance); the calendar lines up 7 Dec–11 Dec and 14–15 Dec.
$ws->setSchedule(1, '2026-12-01', [1 => 7.5, 2 => 7.5, 3 => 7.5, 4 => 7.5, 5 => 7.5], 'DTU');
$ws->addAbsences(1, ['2026-12-24', '2026-12-25'], 'holiday', null, 'DTU');
$cal = ['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-14', '2026-12-15', '2026-12-25'];
$rp  = $ws->rangePlan(1, 'DTU', '2026-12-01', '2026-12-31', '2026-12-10', $cal);
check('target = the whole month, expected = up to and including today', $rp !== null && $rp['target'] === 23 * 450 && $rp['expected'] === 8 * 450, json_encode($rp));
check('days off in the future are credited in advance', $rp['creditedAll'] === 2 * 450 && $rp['credited'] === 0, json_encode($rp));
check('planned = worked + days off + calendar days still to come (today counts what is left of 7.5 h; not a day off)', $rp['remaining'] === 4 * 450 && $rp['planned'] === 720 + 900 + 4 * 450, json_encode($rp));
$ws->setSchedule(1, '2026-12-01', [1 => 4.43, 2 => 4.43, 3 => 4.43, 4 => 4.43, 5 => 4.43], 'DTU');
check('a calendar day is 7.5 h even when the schedule says less', $ws->rangePlan(1, 'DTU', '2026-12-01', '2026-12-31', '2026-12-10', $cal)['remaining'] === 4 * 450);
$ws->setSchedule(1, '2026-12-01', [1 => 7.5, 2 => 7.5, 3 => 7.5, 4 => 7.5, 5 => 7.5], 'DTU');
$punch('2026-12-10', '08:00', '11:00', 'DTU');   // 3 h today
check('today counts what is left of 7.5 h', $ws->rangePlan(1, 'DTU', '2026-12-01', '2026-12-31', '2026-12-10', $cal)['remaining'] === 3 * 450 + (450 - 180));
check('an unknown calendar leaves planned unknown', $ws->rangePlan(1, 'DTU', '2026-12-01', '2026-12-31', '2026-12-10', null)['planned'] === null);
check('a workplace without a schedule has no schedule plan', $ws->rangePlan(1, 'Cafe', '2026-12-01', '2026-12-31', '2026-12-10') === null);
$all = WorkPlan::build($events, $ws, $us, 1, ['DTU', 'Cafe'], ['DTU' => 720, 'Cafe' => 60], '2026-12-01', '2026-12-31', '2026-12-10');
check('build without a calendar connection: DTU keeps its target, Cafe has no plan', count($all) === 1 && $all[0]['place'] === 'DTU' && $all[0]['source'] === 'schedule' && $all[0]['target'] === 23 * 450 && $all[0]['planned'] === null, json_encode($all));

// The whole card: a month overview carries the plan, a single day does not.
$first = (new DateTimeImmutable('now', new DateTimeZone('Europe/Copenhagen')))->modify('first day of this month')->format('Y-m-d');
$ws->setSchedule(1, $first, [1 => 7.5, 2 => 7.5, 3 => 7.5, 4 => 7.5, 5 => 7.5], 'DTU');
$punch($first, '08:00', '12:00', 'DTU Lyngby');
$last = (new DateTimeImmutable($first))->modify('last day of this month')->format('Y-m-d');
$card = $events->overview(1, ['scope' => 'today', 'date' => $first, 'to' => $last]);
$pl   = array_values(array_filter($card['plan'] ?? [], static fn (array $e): bool => $e['place'] === 'DTU'));
check('month overview carries the DTU plan from its schedule', count($pl) === 1 && $pl[0]['source'] === 'schedule' && $pl[0]['target'] >= $pl[0]['expected'] && $pl[0]['worked'] >= 240, json_encode($card['plan'] ?? null));
check('a single day carries no plan', !isset($events->overview(1, ['period' => 'today'])['plan']));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
