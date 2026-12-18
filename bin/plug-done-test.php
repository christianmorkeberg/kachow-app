<?php

declare(strict_types=1);

/** "Your washer is done": the notify_when_done tool and the job that sends the push once a run is over. In-memory SQLite, no network. */
require __DIR__ . '/../vendor/autoload.php';

use App\Home\PlugDone;
use App\Home\PlugOwner;
use App\Home\PlugPower;
use App\Tools\NotifyWhenDone;

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ✓ ' : '  ✗ ') . $l . ($ok || $d === '' ? '' : "  ($d)") . "\n"; }

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT)');
$db->exec("CREATE TABLE user_connections (id INTEGER PRIMARY KEY AUTOINCREMENT, requester_id INT, addressee_id INT, status TEXT, requester_scopes TEXT, addressee_scopes TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$db->exec('CREATE TABLE plug_readings (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, plug TEXT, recorded_at TEXT, watts REAL, total_wh REAL, is_on INT, voltage REAL)');
$db->exec('CREATE TABLE plug_labels (user_id INT, plug TEXT, label TEXT)');
$db->exec('CREATE TABLE plug_programmes (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, plug TEXT, name TEXT, minutes INT, kwh REAL)');
$db->exec('CREATE TABLE plug_run_labels (user_id INT, plug TEXT, run_start TEXT, name TEXT, PRIMARY KEY (user_id, plug, run_start))');
$db->exec('CREATE TABLE plug_done_notify (user_id INT, plug TEXT, created_at TEXT, notified_run_start TEXT, PRIMARY KEY (user_id, plug))');
$db->exec("INSERT INTO users (id, name, email) VALUES (1, 'Owner', 'o@example.test'), (2, 'Partner', 'p@example.test')");
$db->exec("INSERT INTO user_connections (requester_id, addressee_id, status, requester_scopes, addressee_scopes) VALUES (1, 2, 'accepted', 'home', '')");
$plugs = new PlugPower($db);
$owner = new PlugOwner(new \App\Data\Connections($db), $plugs);
$db->exec("INSERT INTO plug_labels VALUES (1, 'wash-aaaa', 'Washer')");

$t0  = 1_800_000_000;                       // the run: 2 h at 1500 W from t0 to t0 + 7200
$ins = $db->prepare('INSERT INTO plug_readings (user_id, plug, recorded_at, watts) VALUES (1, ?, ?, ?)');
$readTo = static function (int $until) use ($ins, $t0): void {
    global $db;
    $db->exec('DELETE FROM plug_readings');
    for ($t = $t0 - 1800; $t <= $until; $t += 60) { $ins->execute(['wash-aaaa', gmdate('Y-m-d H:i:s', $t), ($t >= $t0 && $t < $t0 + 7200) ? 1500.0 : 1.0]); }
};

$readTo($t0 + 7200 + 300);                  // the plug has reported (the run is over 5 minutes ago)
echo "1) asking for the push\n";
$tool = new NotifyWhenDone($plugs, $owner);
$r = $tool->execute(['plug' => 'washer'], 2);   // the partner asks, for the home's plug
check('the partner turns it on for themself on the home\'s plug', ($r['set'] ?? false) === true && $r['notified_about'] === ['Washer'], json_encode($r));
check('it is the partner\'s own subscription, not the owner\'s', count($plugs->doneSubscriptions(2)) === 1 && $plugs->doneSubscriptions(1) === []);
check('no plug named = just a listing', $tool->execute([], 2)['notified_about'] === ['Washer']);
check('an unknown plug is refused', ($tool->execute(['plug' => 'toaster'], 2)['set'] ?? true) === false);
check('without the table: a clear error', (($t = (new NotifyWhenDone(new PlugPower(new PDO('sqlite::memory:'))))->execute(['plug' => 'x'], 1)) && ($t['set'] ?? true) === false));

echo "2) the job\n";
$sent = [];
$job  = new PlugDone($plugs, $owner, static function (int $u, string $title, string $body, string $url) use (&$sent): void { $sent[] = [$u, $title, $body, $url]; });
// the subscription was made "now" in real time; pretend it was made before the run
$db->exec("UPDATE plug_done_notify SET created_at = '" . gmdate('Y-m-d H:i:s', $t0 - 3600) . "'");
$readTo($t0 + 7200 + 300);                  // 5 minutes after the run: not yet
$job->run($t0 + 7200 + 300);
check('5 minutes after it stopped: nothing yet (a pause inside a run is allowed)', $sent === []);
$readTo($t0 + 7200 + 700);
$r = $job->run($t0 + 7200 + 700);
check('11 minutes after: one push to the partner, with a link to the profiles', count($sent) === 1 && $sent[0][0] === 2 && $sent[0][1] === 'Washer is done' && $sent[0][3] === '/?card=plug_profile', json_encode($sent));
check('the body has the length and energy', str_contains($sent[0][2] ?? '', '2h') && str_contains($sent[0][2] ?? '', '3.00 kWh'), $sent[0][2] ?? '');
$job->run($t0 + 7200 + 760);
check('the next minute: not announced again', count($sent) === 1);

echo "3) naming, cost and the guards\n";
$db->exec("UPDATE plug_done_notify SET notified_run_start = NULL");
$db->prepare('INSERT INTO plug_run_labels VALUES (1, ?, ?, ?)')->execute(['wash-aaaa', gmdate('Y-m-d H:i:s', $t0), 'Cotton 60']);
$sent = [];
$jobP = new PlugDone($plugs, $owner, static function (int $u, string $title, string $body, string $url) use (&$sent): void { $sent[] = $body; }, static fn (int $o, DateTimeImmutable $f, DateTimeImmutable $t): array => array_fill_keys(range((int) (floor($f->getTimestamp() / 3600) * 3600), $t->getTimestamp(), 3600), 2.0));
$jobP->run($t0 + 7200 + 700);
check('a labelled run says its programme, and the cost at 2 kr/kWh (3 kWh = 6 kr)', ($sent[0] ?? '') === 'Cotton 60 · 2h · 3.00 kWh · 6.00 kr', json_encode($sent));
$db->exec("UPDATE plug_done_notify SET notified_run_start = NULL, created_at = '" . gmdate('Y-m-d H:i:s', $t0 + 7200 + 600) . "'");
$sent = [];
$jobP->run($t0 + 7200 + 700);
check('a run that ended before the person asked is not announced', $sent === []);
$db->exec("UPDATE plug_done_notify SET created_at = '" . gmdate('Y-m-d H:i:s', $t0 - 3600) . "'");
$readTo($t0 + 7200 + 700 + 4 * 3600);
$jobP->run($t0 + 7200 + 700 + 4 * 3600);
check('a run that ended hours ago (the job was down) is not announced', $sent === []);
$tool->execute(['plug' => 'washer', 'enabled' => false], 2);
check('turning it off removes the subscription', $plugs->doneSubscriptions(2) === []);

echo "4) the status the assistant answers from (report #97: it promised a push that was never coming)\n";
$end = $t0 + 7200;                       // the run's last active minute (about; readings are per minute)
$clock = 0;
$st = new NotifyWhenDone($plugs, $owner, null, static function () use (&$clock): int { return $clock; });
$sub = static function (int $since, ?int $notified = null) use ($db): void {
    $db->exec('DELETE FROM plug_done_notify');
    $db->prepare('INSERT INTO plug_done_notify (user_id, plug, created_at, notified_run_start) VALUES (2, ?, ?, ?)')->execute(['wash-aaaa', gmdate('Y-m-d H:i:s', $since), $notified === null ? null : gmdate('Y-m-d H:i:s', $notified)]);
};
$state = static function () use ($st, &$clock): array { return $st->execute([], 2)['status'][0] ?? []; };

$readTo($end + 300); $clock = $end + 300; $sub($t0 - 3600);
$r = $state();
check('5 min after it stopped: waiting, with the time the push comes', $r['state'] === 'waiting' && $r['push_at'] !== null && str_contains($r['meaning'], 'about'), json_encode($r));

$readTo($end + 700); $clock = $end + 700;
check('11 min after, not yet sent: due (the job is not picking it up) — and told not to promise', $state()['state'] === 'due' && str_contains($state()['meaning'], 'Do NOT promise'));

$sub($t0 - 3600, $t0);
check('already announced', $state()['state'] === 'announced');
check('…and it says plainly that it HAS BEEN sent and is in the bell list', str_contains($state()['meaning'], 'HAS ALREADY BEEN SENT') && str_contains($state()['meaning'], 'bell'));
$db->exec('CREATE TABLE notification_history (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, type TEXT, title TEXT, body TEXT, url TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, read_at TEXT)');
$db->exec("INSERT INTO notification_history (user_id, type, title, body, url, created_at) VALUES (2, 'plug_done', 'Washer is done', '2h', '/', '2026-12-18 11:12:00')");
$stH = new NotifyWhenDone($plugs, $owner, null, static function () use (&$clock): int { return $clock; }, new \App\Data\NotificationHistory($db));
check('with the history: the time it was sent', str_contains($stH->execute([], 2)['status'][0]['meaning'] ?? '', 'at 11:12'));

$sub($end + 600);                        // asked AFTER the run ended — the case of report #97
$r = $state();
check('asked after the run ended: never announced, and it says when it asked', $r['state'] === 'before_request' && str_contains($r['meaning'], 'BEFORE the person asked'), json_encode($r));

$sub($t0 - 3600); $readTo($end + 700 + 4 * 3600); $clock = $end + 700 + 4 * 3600;
check('hours later: too old', $state()['state'] === 'too_old');

$readTo($end + 700); $clock = $end + 700;
$r = $st->execute(['plug' => 'washer'], 2);   
check('turning it on also returns where the last run stands', ($r['set'] ?? false) === true && isset($r['status']['state']) && ($r['status']['last_run']['minutes'] ?? 0) === 120, json_encode($r));
$db->exec("UPDATE plug_done_notify SET created_at = '" . gmdate('Y-m-d H:i:s', $end + 600) . "'");   // (the subscription is stamped with the real clock; the fixture lives in 2027)
check('…and that run, ended before the person asked, is not announced', $state()['state'] === 'before_request');
$db->exec('DELETE FROM plug_readings');
$sub($t0 - 3600);
check('no run in the last 12 hours', $state()['state'] === 'no_run');

$db->exec("CREATE TABLE notification_prefs (user_id INT, type_key TEXT, enabled INT, banner INT DEFAULT 0)");
$off = new NotifyWhenDone($plugs, $owner, new \App\Data\NotificationPrefs($db), static fn (): int => $end + 700);
check('type default on: no warning', !isset($off->execute([], 2)['warning']));
$db->exec("INSERT INTO notification_prefs (user_id, type_key, enabled) VALUES (2, 'plug_done', 0)");
check('type switched off: a warning that no push will be sent', str_contains($off->execute([], 2)['warning'] ?? '', 'switched OFF'));

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail > 0 ? 1 : 0);
