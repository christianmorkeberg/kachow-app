<?php

declare(strict_types=1);

/** Whose plugs a user sees (Home\PlugOwner): their own, or a connected household member's when that person shares "home". In-memory SQLite, no network. */
require __DIR__ . '/../vendor/autoload.php';

use App\Data\Connections;
use App\Home\PlugOwner;
use App\Home\PlugPower;

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ✓ ' : '  ✗ ') . $l . ($ok || $d === '' ? '' : "  ($d)") . "\n"; }

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT)');
$db->exec("CREATE TABLE user_connections (id INTEGER PRIMARY KEY AUTOINCREMENT, requester_id INT, addressee_id INT, status TEXT, requester_scopes TEXT, addressee_scopes TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$db->exec('CREATE TABLE plug_readings (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, plug TEXT, recorded_at TEXT, watts REAL, total_wh REAL, is_on INT, voltage REAL)');
$db->exec('CREATE TABLE plug_labels (user_id INT, plug TEXT, label TEXT)');
$db->exec("INSERT INTO users (id, name, email) VALUES (1, 'Owner', 'o@example.test'), (2, 'Partner', 'p@example.test'), (3, 'Stranger', 's@example.test')");
$plugs = new PlugPower($db);
$owner = new PlugOwner(new Connections($db), $plugs);
$report = fn (int $u, string $plug) => $db->prepare('INSERT INTO plug_readings (user_id, plug, recorded_at, watts) VALUES (?, ?, ?, 5)')->execute([$u, $plug, gmdate('Y-m-d H:i:s')]);
$link = fn (string $status, string $ownerShares) => $db->prepare('INSERT INTO user_connections (requester_id, addressee_id, status, requester_scopes, addressee_scopes) VALUES (1, 2, ?, ?, ?)')->execute([$status, $ownerShares, '']);

echo "1) nobody has plugs\n";
check('everyone is their own owner', $owner->resolve(2) === ['owner_id' => 2, 'shared' => false, 'name' => null]);

echo "2) the owner has plugs, no connection\n";
$report(1, 'plug-aaaa');
check('the owner sees their own', $owner->resolve(1)['owner_id'] === 1 && $owner->resolve(1)['shared'] === false);
check('a stranger does not see them', $owner->resolve(3)['owner_id'] === 3);

echo "3) connected, but \"home\" is not shared\n";
$link('accepted', 'workouts,calendar');
check('the partner still sees nothing of the owner\'s', $owner->resolve(2)['owner_id'] === 2);

echo "4) sharing \"home\" (the Home devices share)\n";
$db->exec("UPDATE user_connections SET requester_scopes = 'workouts,home'");
$r = $owner->resolve(2);
check('the partner sees the owner\'s plugs', $r['owner_id'] === 1 && $r['shared'] === true && $r['name'] === 'Owner', json_encode($r));
check('one-way: the owner is unaffected', $owner->resolve(1)['owner_id'] === 1 && $owner->resolve(1)['shared'] === false);
$db->exec("UPDATE user_connections SET status = 'pending'");
check('a connection that is not accepted does not count', $owner->resolve(2)['owner_id'] === 2);
$db->exec("UPDATE user_connections SET status = 'accepted'");

echo "5) the partner has plugs of their own\n";
$report(2, 'plug-bbbb');
check('their own win', $owner->resolve(2)['owner_id'] === 2 && $owner->resolve(2)['shared'] === false);

echo "6) the owner shares \"home\" but has no plugs that reported\n";
$db->exec('DELETE FROM plug_readings');
check('nothing to share: the partner is their own owner', $owner->resolve(2)['owner_id'] === 2);
check('no database at all: own owner, no error', (new PlugOwner(null, new PlugPower(new PDO('sqlite::memory:'))))->resolve(7)['owner_id'] === 7);

echo "7) naming and switching act on the home's plugs, for anyone in the home\n";
$db->exec('CREATE TABLE plug_commands (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, plug TEXT, want_on INT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, done_at TEXT)');
$report(1, 'plug-aaaa');
$name = new \App\Tools\NamePlug($plugs, $owner);
$named = $name->execute(['plug' => 'plug-aaaa', 'name' => 'Coffee machine'], 2);   // the partner names it
check('the partner can name a plug of the home', ($named['renamed'] ?? false) === true, json_encode($named));
$lab = $db->query("SELECT user_id, label FROM plug_labels WHERE plug = 'plug-aaaa'")->fetch();
check('the name is kept for the home (the owner sees it too)', $lab !== false && (int) $lab['user_id'] === 1 && $lab['label'] === 'Coffee machine', json_encode($lab));

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail > 0 ? 1 : 0);
