<?php

declare(strict_types=1);

namespace App\Tools;

use App\Home\PlugPower;

/** Tool: switch a smart plug on or off. Works through the plug's own script, which picks the command up on its next report (within ~2 s). */
final class SetPlug implements Tool
{
    /** How long to wait for the plug to confirm before answering "sent, not confirmed yet". */
    public const WAIT_SECONDS = 15;

    public function __construct(private PlugPower $plugs, private int $waitSeconds = self::WAIT_SECONDS, private ?\App\Home\PlugOwner $owner = null)
    {
    }

    public function name(): string
    {
        return 'set_plug';
    }

    public function description(): string
    {
        return 'Switches a smart plug on or off — "turn off the dryer plug", "switch the lamp on". `plug` is its name or the end of its id (get_plug_power lists them); `state` is on or off. '
            . 'The plug picks the command up within about 1-2 seconds and the tool waits for it to confirm; tell the user what really happened (confirmed, or sent but not confirmed). '
            . 'Switching off cuts the power: if the plug is named like a freezer, fridge, server, router or anything that must stay on, or it is drawing power right now (a run in progress), ask first unless the user clearly meant it. '
            . 'If it is never confirmed, the plug may be offline or still run the old script (get_plug_script has the new one).';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'plug'  => ['type' => 'string', 'description' => 'The plug: its name or the end of its id.'],
                'state' => ['type' => 'string', 'enum' => ['on', 'off'], 'description' => 'on or off.'],
            ],
            'required' => ['plug', 'state'],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        $userId = $this->owner?->resolve($userId)['owner_id'] ?? $userId;   // the plugs belong to the home: whoever in it asks acts on the same plugs
        $state = strtolower(trim((string) ($arguments['state'] ?? '')));
        if (!in_array($state, ['on', 'off'], true)) {
            return ['set' => false, 'error' => 'state must be "on" or "off".'];
        }
        $all = $this->plugs->plugs($userId);
        $key = PlugPower::match($all, (string) ($arguments['plug'] ?? ''));
        if ($key === null) {
            return ['set' => false, 'error' => 'No single plug matches that. Plugs: ' . ($all === [] ? 'none have reported yet' : implode(', ', array_map(static fn (array $p): string => $p['label'] . ' (' . $p['plug'] . ')', $all))) . '.'];
        }
        $plug = null;
        foreach ($all as $p) {
            if ($p['plug'] === $key) {
                $plug = $p;
            }
        }
        $wantOn = $state === 'on';
        $id     = $this->plugs->requestSwitch($userId, $key, $wantOn);
        if ($id === null) {
            return ['set' => false, 'error' => 'Switching is not set up on the server yet (the plug_commands migration has not been run).'];
        }
        $label = (string) ($plug['label'] ?? $key);
        $offline = ($plug['age_s'] ?? 0) > 300;
        for ($i = 0; $i < $this->waitSeconds * 2; $i++) {
            if ($this->plugs->switchDone($userId, $id)) {
                return ['set' => true, 'confirmed' => true, 'plug' => $label, 'state' => $state];
            }
            usleep(500000);
        }

        return [
            'set' => true, 'confirmed' => false, 'plug' => $label, 'state' => $state,
            'note' => $offline
                ? 'The plug has not reported for a while, so it is probably offline. The command waits for 10 minutes and is applied if it comes back.'
                : 'Sent, but the plug has not confirmed yet. It waits for 10 minutes. If nothing happens, the plug may still run the old script — get_plug_script has the new one that can switch.',
        ];
    }
}
