<?php

declare(strict_types=1);

namespace App\Tools;

use App\Home\PlugPower;

/** Tool: give a smart plug a name ("Dryer"), or clear it. */
final class NamePlug implements Tool
{
    public function __construct(private PlugPower $plugs, private ?\App\Home\PlugOwner $owner = null)
    {
    }

    public function name(): string
    {
        return 'name_plug';
    }

    public function description(): string
    {
        return 'Names a smart plug so the power card and answers use it — "call plug 1a2b the dryer". `plug` is its current name or the end of its id (get_plug_power lists them); '
            . '`name` the new name (empty clears it back to the default).';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'plug' => ['type' => 'string', 'description' => 'The plug: its current name or the end of its id.'],
                'name' => ['type' => 'string', 'description' => 'The new name; empty clears it.'],
            ],
            'required' => ['plug', 'name'],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        $userId = $this->owner?->resolve($userId)['owner_id'] ?? $userId;   // the plugs belong to the home: whoever in it asks acts on the same plugs
        $all = $this->plugs->plugs($userId);
        $key = PlugPower::match($all, (string) ($arguments['plug'] ?? ''));
        if ($key === null) {
            return ['renamed' => false, 'error' => 'No single plug matches that. Plugs: ' . ($all === [] ? 'none have reported yet' : implode(', ', array_map(static fn (array $p): string => $p['label'] . ' (' . $p['plug'] . ')', $all))) . '.'];
        }
        $name = trim((string) ($arguments['name'] ?? ''));
        if (!$this->plugs->rename($userId, $key, $name)) {
            return ['renamed' => false, 'error' => 'Could not save the name (is plug monitoring set up?).'];
        }

        return ['renamed' => true, 'plug' => $key, 'name' => $name === '' ? '(default)' : $name];
    }
}
