<?php

declare(strict_types=1);

namespace App\Tools;

use App\Home\PlugPower;
use App\Home\PlugProfile;

/** Tool: name one of an appliance's programmes ("Programme 2" of the dryer → "Cotton"), or clear the name. */
final class NameProgramme implements Tool
{
    public function __construct(private PlugPower $plugs, private ?\App\Home\PlugOwner $owner = null)
    {
    }

    public function name(): string
    {
        return 'name_programme';
    }

    public function description(): string
    {
        return 'Names a programme of an appliance on a smart plug — runs of similar length and energy, shown as "Programme 1, 2 …" in get_plug_profile — e.g. "programme 2 of the dryer is Cotton". '
            . '`plug` the appliance (name or end of id), `programme` its number or current name, `name` the new name (empty clears it). The name sticks to that kind of run from then on.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'plug'      => ['type' => 'string', 'description' => 'The plug: its name or the end of its id.'],
                'programme' => ['type' => 'string', 'description' => 'The programme: its number as shown ("2") or its current name.'],
                'name'      => ['type' => 'string', 'description' => 'The new name; empty clears it.'],
            ],
            'required' => ['plug', 'programme', 'name'],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        $userId = $this->owner?->resolve($userId)['owner_id'] ?? $userId;   // the plugs belong to the home: whoever in it asks acts on the same plugs
        $all = $this->plugs->plugs($userId);
        $key = PlugPower::match($all, (string) ($arguments['plug'] ?? ''));
        if ($key === null) {
            return ['named' => false, 'error' => 'No single plug matches that. Plugs: ' . ($all === [] ? 'none have reported yet' : implode(', ', array_map(static fn (array $p): string => $p['label'], $all))) . '.'];
        }
        $now   = time();
        $runs  = PlugProfile::runs($this->plugs->readings($userId, $key, $now - 90 * 86400, $now));
        $saved = $this->plugs->programmeNames($userId)[$key] ?? [];
        $progs = PlugProfile::plugProgrammes($runs, $saved, [], $now, null, 'Europe/Copenhagen', $this->plugs->runLabels($userId)[$key] ?? []);
        $want  = trim((string) ($arguments['programme'] ?? ''));
        $hit   = null;
        foreach ($progs as $g) {
            if (!$g['other'] && ((string) $g['n'] === ltrim($want, '#') || mb_strtolower($g['label']) === mb_strtolower($want))) {
                $hit = $g;
                break;
            }
        }
        if ($hit === null) {
            return ['named' => false, 'error' => 'No such programme. This appliance has: ' . ($progs === [] ? 'no runs yet' : implode(', ', array_map(static fn (array $g): string => ($g['other'] ? '' : $g['n'] . ' = ') . $g['label'] . ' (' . $g['runs'] . ' runs)', $progs))) . '.'];
        }
        $name = trim((string) ($arguments['name'] ?? ''));
        if (!$this->plugs->saveProgrammeName($userId, $key, $name, (int) $hit['typical_min'], (float) $hit['kwh_median'])) {
            return ['named' => false, 'error' => 'Could not save the name (the programme table is missing until the migration has been run).'];
        }

        return ['named' => true, 'plug' => $key, 'programme' => $hit['label'], 'name' => $name === '' ? '(cleared)' : $name];
    }
}
