<?php

declare(strict_types=1);

namespace App\Support;

use App\Data\ApiTokens;
use App\Data\LocationPoints;
use App\Data\NotificationPrefs;
use App\Data\UserSettings;
use App\Notify\NotificationTypes;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The orange banner at the top of the app for the problems that must not be missed (tracking stopped, home agent offline). A push can be lost among the others; the
 * banner stays until the problem is gone, because it is worked out from the CURRENT state each time the app asks, not from a message that was sent once.
 * Only for the types the user asked to be shown this way (set_notification_banner); the rules are the ones the pushes use (TrackingHealth, AgentHealth).
 */
final class SystemBanners
{
    public const TZ = 'Europe/Copenhagen';

    /**
     * Pure rules.
     *
     * @param list<string> $types banner types the user turned on
     * @param int|null $lastPointTs newest location point (UTC), null = tracking was never set up
     * @param int|null $agentSilentS seconds since the home agent last checked in, null = never
     *
     * @return list<array{key:string, title:string, text:string, sig:string}>
     */
    public static function evaluate(array $types, ?int $lastPointTs, int $silentHours, ?int $agentSilentS, DateTimeImmutable $now): array
    {
        $out = [];
        $at  = static fn (int $ts): string => (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(self::TZ))->format('D j M H:i');
        if (in_array(NotificationTypes::TRACKING_SILENT, $types, true) && TrackingHealth::shouldAlert($lastPointTs, $now, $silentHours)) {
            $out[] = [
                'key'   => NotificationTypes::TRACKING_SILENT,
                'title' => 'Location tracking has stopped',
                'text'  => 'No position since ' . $at((int) $lastPointTs) . ' (' . self::dur((int) round(($now->getTimestamp() - (int) $lastPointTs) / 60)) . ' ago). Open OwnTracks, check the mode is Move, and tap publish to send one now.',
                'sig'   => (string) $lastPointTs,
            ];
        }
        if (in_array(NotificationTypes::HOME_AGENT_OFFLINE, $types, true) && AgentHealth::shouldAlert($agentSilentS, $now)) {
            $seen = $now->getTimestamp() - (int) $agentSilentS;
            $out[] = [
                'key'   => NotificationTypes::HOME_AGENT_OFFLINE,
                'title' => 'Home agent offline',
                'text'  => 'The Pico has not checked in since ' . $at($seen) . ' (' . self::dur((int) round(((int) $agentSilentS) / 60)) . ' ago), so lights, thermostats and routines that need it will not work. Check its power and that the router is up.',
                'sig'   => (string) intdiv($seen, 60),
            ];
        }

        return $out;
    }

    /** @return list<array{key:string, title:string, text:string, sig:string}> the banners to show this user right now */
    public static function active(int $userId, ?DateTimeImmutable $now = null): array
    {
        $types = (new NotificationPrefs())->bannerTypes($userId);
        if ($types === []) {
            return [];
        }
        $now ??= new DateTimeImmutable('now', new DateTimeZone(self::TZ));
        $lastTs = null;
        $silentS = null;
        try {
            $last   = (new LocationPoints())->latest($userId);
            $parsed = $last === null ? false : strtotime($last['recorded_at'] . ' UTC');
            $lastTs = $parsed === false ? null : $parsed;
        } catch (\Throwable) {
            $lastTs = null;
        }
        try {
            $silentS = (new ApiTokens())->secondsSinceUse($userId, \App\Data\AgentCommands::SCOPE);
        } catch (\Throwable) {
            $silentS = null;
        }
        $hours = TrackingHealth::silentHours((new UserSettings())->get($userId, 'location_silent_alert_hours'));

        return self::evaluate($types, $lastTs, $hours, $silentS, $now);
    }

    private static function dur(int $minutes): string
    {
        $minutes = max(0, $minutes);
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return $h === 0 ? $m . 'm' : ($m === 0 ? $h . 'h' : $h . 'h ' . $m . 'm');
    }
}
