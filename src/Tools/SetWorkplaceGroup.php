<?php

declare(strict_types=1);

namespace App\Tools;

use App\Data\UserSettings;
use App\Data\WorkEvents;
use App\Support\WorkPlaceGroups;

/** Tool: tell the assistant that several workplace labels are the same work ("DTU", "DTU Risø", "DTU Lyngby" → DTU). From then on they count as one everywhere. */
final class SetWorkplaceGroup implements Tool
{
    public function __construct(private UserSettings $settings, private WorkEvents $events)
    {
    }

    public function name(): string
    {
        return 'set_workplace_group';
    }

    public function description(): string
    {
        return 'Makes several workplace labels count as ONE workplace everywhere (the hours card, balances, summaries, exports): "DTU Risø and DTU Lyngby are both DTU". '
            . '`group` is the name they should show under (e.g. "DTU"); `places` the labels that belong to it (the full list — it replaces the group\'s old list; the group\'s own name need not be repeated). '
            . 'Empty `places` removes the group. Without `group` it lists the current groups and the labels the clock has used (use those exact labels). Past and future hours both follow it at once; nothing is rewritten.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'group'  => ['type' => 'string', 'description' => 'The workplace name to show, e.g. "DTU". Omit to just list.'],
                'places' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'All the labels that are this workplace, e.g. ["DTU Risø", "DTU Lyngby"]. Empty = remove the group.'],
            ],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        $raw   = (string) ($this->settings->get($userId, 'work_place_groups') ?? '');
        $group = trim((string) ($arguments['group'] ?? ''));
        if ($group === '') {
            return ['groups' => WorkPlaceGroups::groups($raw), 'labels_in_use' => $this->events->knownPlaces($userId)];
        }
        $places = is_array($arguments['places'] ?? null) ? array_values(array_filter(array_map('strval', $arguments['places']))) : [];
        $new    = WorkPlaceGroups::set($raw, mb_substr($group, 0, 64), $places);
        if (mb_strlen($new) > 255) {
            return ['saved' => false, 'error' => 'Too many groups to store (255 characters in all).'];
        }
        $this->settings->set($userId, 'work_place_groups', $new);

        return ['saved' => true, 'group' => $group, 'places' => $places, 'removed' => $places === [], 'groups' => WorkPlaceGroups::groups($new),
            'note' => $places === [] ? 'The group is gone; its places count separately again.' : 'These now count as one workplace named ' . $group . ' on the hours card and everywhere else.'];
    }
}
