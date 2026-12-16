<?php

declare(strict_types=1);

/**
 * Notification history: Data\NotificationHistory and Notifier recording what it sends. In-memory
 * SQLite, no network — the push sender is a stand-in:
 *   php -d extension=php_pdo_sqlite bin/notification-history-test.php
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Data\NotificationHistory;
use App\Data\NotificationPrefs;
use App\Data\PushSubscriptions;
use App\Notify\NotificationTypes;
use App\Notify\Notifier;
use App\Notify\Sender;

if (!extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "pdo_sqlite not loaded — re-run with:\n  php -d extension=php_pdo_sqlite bin/notification-history-test.php\n");
    exit(2);
}

$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$label}\n"; }
    else     { $fail++; echo "  ✗ {$label}" . ($detail !== '' ? "  ({$detail})" : '') . "\n"; }
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('CREATE TABLE notification_history (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, type TEXT, title TEXT, body TEXT, url TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, read_at TEXT)');
$db->sqliteCreateFunction('NOW', static fn (): string => gmdate('Y-m-d H:i:s'), 0);   // MySQL function used by PushSubscriptions::touch
$h = new NotificationHistory($db);

echo "1) storing and listing\n";
$a = $h->add(1, 'reminder', 'Reminder', 'Call mum', '/?card=reminder&rid=5');
$b = $h->add(1, 'scheduled_task', 'Weather', 'Rain at 15:00', '/?conv=288');
$c = $h->add(1, 'checkout_nudge', 'Still clocked in', 'Since 08:50', null);
$h->add(2, 'reminder', 'Someone else', 'private', null);
$list = $h->list(1);
check('newest first, only this user', array_column($list, 'id') === [$c, $b, $a], json_encode(array_column($list, 'id')));
check('title, body, link and unread state', $list[1]['title'] === 'Weather' && $list[1]['url'] === '/?conv=288' && $list[1]['read'] === false);
check('a push with no link keeps null', $list[0]['url'] === null);
check('unread count', $h->unreadCount(1) === 3 && $h->unreadCount(2) === 1);
check('paging back', array_column($h->list(1, 50, $b), 'id') === [$a]);
check('long text is capped', mb_strlen($h->list(1, 1)[0]['title']) <= 200 && $h->add(1, 'x', str_repeat('t', 500), str_repeat('b', 5000), null) > 0
    && mb_strlen($h->list(1, 1)[0]['body']) <= 2000);

echo "\n2) reading\n";
check('marking one read', $h->markRead(1, $a) === true && $h->markRead(1, $a) === false);
check("another user's entry cannot be marked", $h->markRead(2, $b) === false && $h->unreadCount(1) === 3);
check('opening what it points to reads it', $h->markReadByUrl(1, '/?conv=288') === 1);
check('a different link does not', $h->markReadByUrl(1, '/?conv=999') === 0);
check('read-all', $h->markAllRead(1) >= 1 && $h->unreadCount(1) === 0 && $h->unreadCount(2) === 1);
check('read state is reported', $h->list(1)[0]['read'] === true);

echo "\n3) retention\n";
$old = $h->add(1, 'reminder', 'Old', 'x', null);
$db->exec("UPDATE notification_history SET created_at = '2000-01-01 00:00:00' WHERE id = {$old}");
check('old entries are purged, recent ones kept', $h->purgeOld(1) === 1 && !in_array($old, array_column($h->list(1, 100), 'id'), true) && count($h->list(1)) >= 3);

echo "\n4) Notifier records what it sends\n";
$db->exec('CREATE TABLE push_subscriptions (id INTEGER PRIMARY KEY, user_id INT, endpoint TEXT, endpoint_hash TEXT, p256dh TEXT, auth TEXT, created_at TEXT, last_sent_at TEXT)');
$db->exec('CREATE TABLE notification_prefs (user_id INT, type_key TEXT, enabled INT)');
$sender = new class implements Sender {
    public array $sent = [];
    public function send(array $sub, string $payload): string { $this->sent[] = $payload; return 'ok'; }
};
$n = new Notifier(new PushSubscriptions($db), new NotificationPrefs($db), $sender, $h);
$before = count($h->list(1, 100));
$reached = $n->notify(1, NotificationTypes::REMINDER, 'Reminder', 'Buy milk', '/?card=reminder&rid=9');
check('with no device the push reaches nobody …', $reached === 0);
check('… yet it is in the history (a missed push can still be read)', count($h->list(1, 100)) === $before + 1 && $h->list(1)[0]['body'] === 'Buy milk');
$db->exec("INSERT INTO push_subscriptions (id, user_id, endpoint, p256dh, auth) VALUES (1, 1, 'https://push.example/1', 'k', 'a')");
check('with a device it is sent AND recorded', $n->notify(1, NotificationTypes::WORK_LOG_NUDGE, 'Log your day', 'What did you do?') === 1 && count($sender->sent) === 1);
$e = $h->list(1)[0];
check('the default tap target is recorded', $e['url'] === NotificationTypes::deepLink(NotificationTypes::WORK_LOG_NUDGE) && $e['url'] !== null, (string) $e['url']);
$db->exec("INSERT INTO notification_prefs (user_id, type_key, enabled) VALUES (1, 'weekly_summary', 0)");
$cnt = count($h->list(1, 100));
$n->notify(1, NotificationTypes::WEEKLY_SUMMARY, 'Week', 'summary');
check('a type the user turned off is neither sent nor listed', count($h->list(1, 100)) === $cnt);
$n->sendTest(1);
check('a test push is not history', count($h->list(1, 100)) === $cnt);
$broken = new Notifier(new PushSubscriptions($db), new NotificationPrefs($db), $sender, new NotificationHistory(new PDO('sqlite::memory:')));
check('a failing history never blocks the push', $broken->notify(1, NotificationTypes::REMINDER, 'R', 'b') === 1);

echo "\n4b) a push that does not arrive leaves a trace (per-device result)\n";
$sender2 = new class implements Sender {
    public string $result = 'expired';
    public function send(array $sub, string $payload): string { return $this->result; }
    public function lastDetail(): ?string { return $this->result === 'ok' ? null : '410 Gone'; }
};
$db->exec('DELETE FROM push_subscriptions');
$n2 = new Notifier(new PushSubscriptions($db), new NotificationPrefs($db), $sender2, $h);
$n2->sendTest(1);
check('no device: devices 0, nothing sent', $n2->lastDelivery()['devices'] === 0 && $n2->lastDelivery()['ok'] === 0 && $n2->lastDelivery()['results'] === []);
$db->exec("INSERT INTO push_subscriptions (id, user_id, endpoint, endpoint_hash, p256dh, auth) VALUES (7, 1, 'https://push.example/7', '" . hash('sha256', 'https://push.example/7') . "', 'k', 'a')");
check('an expired subscription is reported with its reason …', $n2->sendTest(1) === 0 && $n2->lastDelivery()['results'][0]['result'] === 'expired' && $n2->lastDelivery()['results'][0]['detail'] === '410 Gone' && $n2->lastDelivery()['devices'] === 1);
check('… and removed, so the phone can register again', (int) $db->query('SELECT COUNT(*) FROM push_subscriptions WHERE id = 7')->fetchColumn() === 0);
$db->exec("INSERT INTO push_subscriptions (id, user_id, endpoint, endpoint_hash, p256dh, auth) VALUES (8, 1, 'https://push.example/8', '" . hash('sha256', 'https://push.example/8') . "', 'k', 'a')");
$sender2->result = 'failed';
check('a transient failure keeps the subscription', $n2->sendTest(1) === 0 && (int) $db->query('SELECT COUNT(*) FROM push_subscriptions WHERE id = 8')->fetchColumn() === 1 && $n2->lastDelivery()['results'][0]['result'] === 'failed');
$sender2->result = 'ok';
check('a success is counted', $n2->sendTest(1) === 1 && $n2->lastDelivery()['ok'] === 1 && $n2->lastDelivery()['results'][0]['detail'] === null);

echo "\n5) the developer's feedback push\n";
check('it opens the open reports', NotificationTypes::deepLink(NotificationTypes::FEEDBACK_REPORT) === '/?card=feedback');
check('it is a developer-only type', NotificationTypes::isAdminOnly(NotificationTypes::FEEDBACK_REPORT) && !NotificationTypes::isAdminOnly(NotificationTypes::REMINDER));
$prefs = new NotificationPrefs($db);
$keys  = static fn (array $rows): array => array_column($rows, 'key');
check('settings offer it to an admin', in_array('feedback_report', $keys($prefs->forUser(1, true)), true));
check('… but not to everyone else', !in_array('feedback_report', $keys($prefs->forUser(1)), true) && !in_array('feedback_report', $keys($prefs->forUser(1, false)), true));
check('everyone still gets all the other types (the owner-only ones — developer reports, recruiter links — are the 2 extra for an admin)', count($prefs->forUser(1)) === count($prefs->forUser(1, true)) - 2);
check('recruiter link activity is an admin-only type', in_array('recruiter', $keys($prefs->forUser(1, true)), true) && !in_array('recruiter', $keys($prefs->forUser(1)), true));
$before = count($h->list(1, 100));
$n->notify(1, NotificationTypes::FEEDBACK_REPORT, 'Feedback #7 from Alex', 'The weather icons jump');
$e = $h->list(1)[0];
check('it is sent, kept in the bell list and links to the card', count($h->list(1, 100)) === $before + 1 && $e['type'] === 'feedback_report'
    && $e['url'] === '/?card=feedback' && str_contains($e['title'], '#7'));

echo "\n== routine notification sheet link ==\n";
$u = \App\Tools\NotifyMe::sheetUrl(512, 7, 'attention', ['DSB', 'D|TU', '', 'Split…', 'a', 'b', 'c']);
parse_str((string) parse_url($u, PHP_URL_QUERY), $q);
check('the link opens the sheet for that conversation and routine', $q['conv'] === '512' && $q['sheet'] === '1' && $q['task'] === '7' && $q['mood'] === 'attention');
check('buttons: cleaned, | removed, empties dropped, at most 4', $q['b'] === 'DSB|D/TU|Split…|a');
check('no buttons / plain info mood adds neither', !str_contains(\App\Tools\NotifyMe::sheetUrl(512, 7, 'info', []), 'b=') && !str_contains(\App\Tools\NotifyMe::sheetUrl(512, 7, 'bogus', []), 'mood'));
$h->add(1, 'scheduled_task', 'Missing workplace', 'x', $u);
check('opening the conversation also reads its sheet-link notification', $h->markReadByUrl(1, '/?conv=512') === 1);

echo "\n== a tap on the push marks its entry read ==\n";
$h->add(1, 'work_clock_gap', 'Old', 'older one', '/');
$h->add(1, 'work_clock_gap', 'New', 'newer one', '/');
$unreadGap = static fn (): array => array_values(array_filter($h->list(1, 100), static fn (array $r): bool => $r['type'] === 'work_clock_gap' && !$r['read']));
check('plain link: only the newest of the type is read', $h->markNewestOfType(1, 'work_clock_gap') === 1 && count($unreadGap()) === 1 && $unreadGap()[0]['title'] === 'Old');
check('nothing unread of that type → nothing changes', $h->markNewestOfType(1, 'no_such_type') === 0);
check('another user cannot read it', $h->markNewestOfType(2, 'work_clock_gap') === 0 && count($unreadGap()) === 1);

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail > 0 ? 1 : 0);
