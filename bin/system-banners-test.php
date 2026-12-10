<?php

declare(strict_types=1);

/** The orange top-of-app banners: which ones show, and when. Pure; no database. php bin/system-banners-test.php */

require __DIR__ . '/../vendor/autoload.php';

use App\Notify\NotificationTypes;
use App\Support\SystemBanners;

$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$label}\n"; } else { $fail++; echo "  ✗ {$label}" . ($detail !== '' ? "  ({$detail})" : '') . "\n"; }
}

$tz   = new DateTimeZone('Europe/Copenhagen');
$now  = new DateTimeImmutable('2026-12-10 15:00', $tz);
$old  = (new DateTimeImmutable('2026-12-09 12:00', $tz))->getTimestamp();
$new  = (new DateTimeImmutable('2026-12-10 14:30', $tz))->getTimestamp();
$both = [NotificationTypes::TRACKING_SILENT, NotificationTypes::HOME_AGENT_OFFLINE];

echo "Banners\n";
check('nothing switched on: nothing shown', SystemBanners::evaluate([], $old, 2, 7200, $now) === []);
$b = SystemBanners::evaluate($both, $old, 2, null, $now);
check('tracking silent: one banner', count($b) === 1 && $b[0]['key'] === 'tracking_silent', json_encode($b));
check('banner names the last position and how long ago', str_contains($b[0]['text'] ?? '', 'Wed 9 Dec 12:00') && str_contains($b[0]['text'], '27h ago'), $b[0]['text'] ?? '');
check('fresh position: no tracking banner', SystemBanners::evaluate($both, $new, 2, null, $now) === []);
check('tracking never set up: no banner', SystemBanners::evaluate($both, null, 2, null, $now) === []);
check('only the switched-on type shows', SystemBanners::evaluate([NotificationTypes::HOME_AGENT_OFFLINE], $old, 2, null, $now) === []);
$a = SystemBanners::evaluate($both, $new, 2, 3600, $now);
check('home agent silent for an hour: banner', count($a) === 1 && $a[0]['key'] === 'home_agent_offline', json_encode($a));
check('agent banner says when it was last seen', str_contains($a[0]['text'] ?? '', 'Thu 10 Dec 14:00') && str_contains($a[0]['text'], '1h ago'), $a[0]['text'] ?? '');
check('agent seen 5 minutes ago: no banner', SystemBanners::evaluate($both, $new, 2, 300, $now) === []);
check('agent banner is silent at night, like the push', SystemBanners::evaluate($both, $new, 2, 7200, new DateTimeImmutable('2026-12-10 03:00', $tz)) === []);
check('both problems: two banners', count(SystemBanners::evaluate($both, $old, 2, 3600, $now)) === 2);
check('signature changes with a new outage', SystemBanners::evaluate($both, $old, 2, null, $now)[0]['sig'] !== SystemBanners::evaluate($both, $old - 3600, 2, null, $now)[0]['sig']);
check('only these two types support a banner', NotificationTypes::bannerKeys() === ['tracking_silent', 'home_agent_offline'], json_encode(NotificationTypes::bannerKeys()));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
