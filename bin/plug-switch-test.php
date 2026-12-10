<?php

declare(strict_types=1);

/** Switching a plug from the assistant: the command queue and the tool's answers. In-memory SQLite stands in for MySQL. php bin/plug-switch-test.php */

require __DIR__ . '/../vendor/autoload.php';

use App\Home\PlugPower;
use App\Tools\SetPlug;

$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$label}\n"; } else { $fail++; echo "  ✗ {$label}" . ($detail !== '' ? "  ({$detail})" : '') . "\n"; }
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('CREATE TABLE plug_commands (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, plug TEXT, want_on INT, created_at TEXT, done_at TEXT NULL)');
$db->exec('CREATE TABLE plug_readings (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, plug TEXT, recorded_at TEXT, watts REAL, total_wh REAL NULL, is_on INT NULL, voltage REAL NULL)');
$p = new PlugPower($db);

echo "Command queue\n";
check('nothing pending to begin with', $p->pendingSwitch(1, 'shellyplugmg3-AABB11') === null);
$id = $p->requestSwitch(1, 'shellyplugmg3-AABB11', false);
check('a request is queued', $id !== null && $p->pendingSwitch(1, 'shellyplugmg3-AABB11') === false);
check('only for that plug and user', $p->pendingSwitch(1, 'shellyplugmg3-CCDD22') === null && $p->pendingSwitch(2, 'shellyplugmg3-AABB11') === null);
$p->record(1, 'shellyplugmg3-AABB11', 40.0, 100.0, true, 230.0);
check('a report still on keeps the command waiting', $p->pendingSwitch(1, 'shellyplugmg3-AABB11') === false && !$p->switchDone(1, (int) $id));
$p->record(1, 'shellyplugmg3-AABB11', 0.0, 100.0, false, 230.0);
check('a report showing off finishes it', $p->pendingSwitch(1, 'shellyplugmg3-AABB11') === null && $p->switchDone(1, (int) $id));
$a = $p->requestSwitch(1, 'shellyplugmg3-AABB11', true);
$b = $p->requestSwitch(1, 'shellyplugmg3-AABB11', false);
check('a newer request replaces an unfinished one', $p->pendingSwitch(1, 'shellyplugmg3-AABB11') === false && $p->switchDone(1, (int) $a));
$db->exec("UPDATE plug_commands SET created_at = '" . gmdate('Y-m-d H:i:s', time() - 700) . "' WHERE id = " . (int) $b);
check('a command older than 10 minutes is no longer handed out', $p->pendingSwitch(1, 'shellyplugmg3-AABB11') === null);
check('bad plug id refused', $p->requestSwitch(1, 'x y', true) === null);

echo "\nTool\n";
$db->exec('CREATE TABLE plug_labels (user_id INT, plug TEXT, label TEXT)');
$db->exec("INSERT INTO plug_labels VALUES (1, 'shellyplugmg3-AABB11', 'Dryer'), (1, 'shellyplugmg3-CCDD22', 'Lamp')");
foreach (['AABB11', 'CCDD22'] as $x) {
    $p->record(1, 'shellyplugmg3-' . $x, 10.0, 5.0, true, 230.0);
}
$tool = new SetPlug($p, 0);
check('bad state refused', ($tool->execute(['plug' => 'dryer', 'state' => 'maybe'], 1)['set'] ?? true) === false);
check('unknown plug lists the plugs', str_contains((string) ($tool->execute(['plug' => 'oven', 'state' => 'off'], 1)['error'] ?? ''), 'Dryer'));
$r = $tool->execute(['plug' => 'dryer', 'state' => 'off'], 1);
check('sent but unconfirmed is reported as such', ($r['set'] ?? false) === true && ($r['confirmed'] ?? true) === false && $r['plug'] === 'Dryer', json_encode($r));
check('the command is waiting for the plug', $p->pendingSwitch(1, 'shellyplugmg3-AABB11') === false);
$p->record(1, 'shellyplugmg3-AABB11', 0.0, 5.0, false, 230.0);
check('and is finished by the plug reporting off', $p->pendingSwitch(1, 'shellyplugmg3-AABB11') === null);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
