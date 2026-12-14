<?php

declare(strict_types=1);

/**
 * "Your washer is done" push — run every minute (cPanel entry or the dispatcher: system task "Appliance done").
 *
 * For each person who asked (notify_when_done) it looks at the plug's latest run and, once the plug has been under 15 W for 10 minutes, sends one push
 * (programme, length, energy, cost). Claimed per person, plug and run, so overlapping runs never send twice. Exits quietly if push isn't configured or the table is not there.
 *
 *     * * * * * php /home/kachowdk/assistant-app/bin/plug-done-cron.php >/dev/null 2>&1
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../config.php';

\App\Support\SystemTaskGuard::begin('plug_done');

use App\Energy\PowerPrices;
use App\Home\PlugDone;
use App\Home\PlugOwner;
use App\Home\PlugPower;
use App\Home\PlugPrices;
use App\Notify\NotificationTypes;
use App\Notify\Notifier;
use App\Notify\WebPush;

if (!WebPush::isConfigured()) {
    fwrite(STDERR, "plug-done-cron: VAPID not configured; nothing to do.\n");
    exit(0);
}

$plugs = new PlugPower();
if ($plugs->doneSubscriptions() === []) {
    exit(0);   // nobody asked (or the table is not there yet): one query and out
}
$notifier = Notifier::fromEnv();
$prices   = PowerPrices::standard();
$job = new PlugDone(
    $plugs,
    new PlugOwner(null, $plugs),
    static function (int $userId, string $title, string $body, string $url) use ($notifier): void {
        $notifier->notify($userId, NotificationTypes::PLUG_DONE, $title, $body, $url);
    },
    static fn (int $ownerId, \DateTimeImmutable $from, \DateTimeImmutable $to): array => PlugPrices::map($prices->forUser($ownerId), $from, $to),
);
$r = $job->run(time());
if ($r['sent'] > 0) {
    fwrite(STDERR, 'plug-done-cron: sent ' . $r['sent'] . ' of ' . $r['checked'] . " checked.\n");
}
