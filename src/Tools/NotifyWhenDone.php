<?php

declare(strict_types=1);

namespace App\Tools;

use App\Home\PlugPower;

/** Tool: a push to the person asking when a run of an appliance on a smart plug has finished ("let me know when the washer is done"). Per person and plug. */
final class NotifyWhenDone implements Tool
{
    public function __construct(private PlugPower $plugs, private ?\App\Home\PlugOwner $owner = null)
    {
    }

    public function name(): string
    {
        return 'notify_when_done';
    }

    public function description(): string
    {
        return 'Turns a push notification on or off for ONE appliance on a smart plug (washer, dryer, dishwasher …): the person asking gets "<appliance> is done" with the programme, length, energy and cost when its run has finished. '
            . 'Use for "let me know when the washer is done", "notify me when the dryer finishes", "stop telling me about the dishwasher". It is per person: it only notifies the one who asks (the other people in the home ask for themselves). '
            . 'A run counts as finished when the plug has drawn under 15 W for 10 minutes, so the push comes about 10 minutes after it stops; only appliances with runs (at least 10 minutes above 15 W) can be announced. '
            . '`plug` the appliance (name or end of id), `enabled` true (default) or false. Without `plug` it only lists what this person is notified about.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'plug'    => ['type' => 'string', 'description' => 'The plug: its name or the end of its id. Omit to list what is turned on.'],
                'enabled' => ['type' => 'boolean', 'description' => 'true (default) = notify when done; false = stop.'],
            ],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        $ownerId = $this->owner?->resolve($userId)['owner_id'] ?? $userId;   // the plugs belong to the home; the subscription is the asking person's own
        $all     = $this->plugs->plugs($ownerId);
        $labelOf = static function (string $plug) use ($all): string {
            foreach ($all as $p) {
                if ($p['plug'] === $plug) {
                    return (string) $p['label'];
                }
            }

            return $plug;
        };
        $listing = fn (): array => array_map(fn (array $s): string => $labelOf($s['plug']), $this->plugs->doneSubscriptions($userId));

        $what = trim((string) ($arguments['plug'] ?? ''));
        if ($what === '') {
            return ['notified_about' => $listing(), 'note' => $listing() === [] ? 'No appliance is turned on for this person. Ask which one (name_plug names them).' : 'These appliances send this person a push when a run is done.'];
        }
        $key = PlugPower::match($all, $what);
        if ($key === null) {
            return ['set' => false, 'error' => 'No single plug matches that. Plugs: ' . ($all === [] ? 'none have reported yet' : implode(', ', array_map(static fn (array $p): string => $p['label'], $all))) . '.'];
        }
        $on = !array_key_exists('enabled', $arguments) || filter_var($arguments['enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
        if (!$this->plugs->doneSubscribe($userId, $key, $on)) {
            return ['set' => false, 'error' => 'Could not save it (the notification table is missing until the migration has been run).'];
        }

        return [
            'set'            => true,
            'appliance'      => $labelOf($key),
            'notify'         => $on,
            'notified_about' => $listing(),
            'note'           => $on
                ? 'This person gets a push about 10 minutes after a run of this appliance ends (under 15 W for 10 minutes). Runs that ended before now are not announced. The "Appliance is done" notification type must be on in their notification settings.'
                : 'No more pushes about this appliance for this person.',
        ];
    }
}
