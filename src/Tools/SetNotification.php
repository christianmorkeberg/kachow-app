<?php

declare(strict_types=1);

namespace App\Tools;

use App\Data\NotificationPrefs;
use App\Notify\NotificationTypes;

/**
 * Tool: switch one TYPE of push notification on or off for the person ("stop telling me when the radiators have confirmed") — the same switches as the notification list in Settings.
 * Not for one routine's or scheduled task's notification (update_routine / set_scheduled_task_active) and not for the orange banner (set_notification_banner).
 */
final class SetNotification implements Tool
{
    public function __construct(private NotificationPrefs $prefs)
    {
    }

    public function name(): string
    {
        return 'set_notification';
    }

    public function description(): string
    {
        $list = implode('; ', array_map(
            static fn (array $t): string => $t['key'] . ' — ' . $t['label'],
            array_values(array_filter(NotificationTypes::all(), static fn (array $t): bool => !NotificationTypes::isAdminOnly($t['key'])))
        ));

        return 'Turns one kind of push notification on or off for the user, like the switches in Settings: "stop telling me when the radiators have confirmed", "no more weekly summary", Danish "slå notifikationen fra". '
            . 'Not for one routine\'s or scheduled task\'s own notification (update_routine notify=false / set_scheduled_task_active), and not for the orange banner (set_notification_banner). '
            . 'Pass `type` (the key or the label) and `on` (true = on, false = off). Kinds: ' . $list . '. '
            . 'thermostat_confirmed is the "radiators are now set to …" note after a valve confirms; switched off, they still hear from Kachow if a valve does NOT confirm.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'type' => ['type' => 'string', 'description' => 'The notification kind: its key (e.g. thermostat_confirmed) or its label.'],
                'on'   => ['type' => 'boolean', 'description' => 'true = send it, false = stop sending it.'],
            ],
            'required' => ['type', 'on'],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        $want = mb_strtolower(trim((string) ($arguments['type'] ?? '')));
        if (!array_key_exists('on', $arguments)) {
            return ['saved' => false, 'error' => 'Say whether it should be on or off.'];
        }
        $on    = filter_var($arguments['on'], FILTER_VALIDATE_BOOLEAN);
        $match = null;
        foreach (NotificationTypes::all() as $t) {
            if (NotificationTypes::isAdminOnly($t['key'])) {
                continue;
            }
            if ($want !== '' && ($want === $t['key'] || $want === mb_strtolower($t['label']))) {
                $match = $t;
                break;
            }
        }
        if ($match === null && $want !== '') {
            foreach (NotificationTypes::all() as $t) {
                if (!NotificationTypes::isAdminOnly($t['key']) && (str_contains(mb_strtolower($t['label']), $want) || str_contains($t['key'], $want))) {
                    $match = $t;
                    break;
                }
            }
        }
        if ($match === null) {
            return ['saved' => false, 'error' => 'No such notification. These exist: ' . implode(', ', array_map(
                static fn (array $t): string => $t['key'],
                array_values(array_filter(NotificationTypes::all(), static fn (array $t): bool => !NotificationTypes::isAdminOnly($t['key'])))
            )) . '.'];
        }
        try {
            $this->prefs->set($userId, $match['key'], $on);
        } catch (\Throwable $e) {
            return ['saved' => false, 'error' => 'Could not save it.'];
        }

        return [
            'saved' => true, 'type' => $match['key'], 'label' => $match['label'], 'on' => $on,
            'note' => $on ? 'Switched on.' : 'Switched off — it can be turned on again here or in Settings.'
                . ($match['key'] === NotificationTypes::THERMOSTAT_CONFIRMED ? ' A radiator that does not confirm is still reported.' : ''),
        ];
    }
}
