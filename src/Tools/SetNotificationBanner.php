<?php

declare(strict_types=1);

namespace App\Tools;

use App\Data\NotificationPrefs;
use App\Notify\NotificationTypes;

/** Tool: show a notification type as an orange banner at the top of the app for as long as the problem lasts (tracking stopped, home agent offline), or stop doing that. */
final class SetNotificationBanner implements Tool
{
    public function __construct(private NotificationPrefs $prefs)
    {
    }

    public function name(): string
    {
        return 'set_notification_banner';
    }

    public function description(): string
    {
        $list = implode(', ', array_map(static fn (string $k): string => $k . ' (' . (NotificationTypes::all()[array_search($k, NotificationTypes::keys(), true)]['label'] ?? $k) . ')', NotificationTypes::bannerKeys()));

        return 'Makes a notification ALSO show as an orange banner at the top of the app, staying up for as long as the problem lasts (it clears by itself once it is fixed) — for the things that must not be '
            . 'missed among the pushes. Only these types support it: ' . $list . '. `type` is the key or the label; `on` true to show the banner, false to stop. The push itself is not changed.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'type' => ['type' => 'string', 'description' => 'tracking_silent (tracking stopped) or home_agent_offline, or its label.'],
                'on'   => ['type' => 'boolean', 'description' => 'true = show the banner (default), false = stop showing it.'],
            ],
            'required' => ['type'],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        $want  = mb_strtolower(trim((string) ($arguments['type'] ?? '')));
        $on    = !array_key_exists('on', $arguments) || (bool) $arguments['on'];
        $match = null;
        foreach (NotificationTypes::all() as $t) {
            if (!NotificationTypes::supportsBanner($t['key'])) {
                continue;
            }
            if ($want === $t['key'] || $want === mb_strtolower($t['label']) || ($want !== '' && (str_contains(mb_strtolower($t['label']), $want) || str_contains($t['key'], $want)))) {
                $match = $t;
                break;
            }
        }
        if ($match === null) {
            return ['saved' => false, 'error' => 'That type cannot be a banner. These can: ' . implode(', ', NotificationTypes::bannerKeys()) . '.'];
        }
        if (!$this->prefs->setBanner($userId, $match['key'], $on)) {
            return ['saved' => false, 'error' => 'Could not save it (the banner setting needs its database migration to be run first).'];
        }

        return ['saved' => true, 'type' => $match['key'], 'label' => $match['label'], 'banner' => $on, 'note' => $on ? 'It shows at the top of the app while the problem lasts and goes away by itself when fixed.' : 'No banner any more; the push is unchanged.'];
    }
}
