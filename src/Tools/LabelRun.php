<?php

declare(strict_types=1);

namespace App\Tools;

use App\Home\PlugPower;
use App\Home\PlugProfile;

/** Tool: tell which programme ONE run of an appliance was ("last night the washer was on Cotton 30"), so the appliance's profiles separate and name it correctly. */
final class LabelRun implements Tool
{
    private const TZ = 'Europe/Copenhagen';

    public function __construct(private PlugPower $plugs, private ?\App\Home\PlugOwner $owner = null)
    {
    }

    public function name(): string
    {
        return 'label_run';
    }

    public function description(): string
    {
        return 'Records which programme ONE run of an appliance on a smart plug was. Use it EVERY time the user tells which programme a wash / dry / dishwasher run was on — "the washer was on cotton 30 last night", '
            . '"the run this morning was eco" — instead of just replying: the plug only measures power and time and cannot know the programme, so what the user says is the only source. The labelled run gets its own '
            . 'programme of that name in get_plug_profile, and later runs that look like it are named the same. `plug` the appliance (name or end of id), `programme` the programme name as the user said it, '
            . '`when` the local date and time the run started or was running ("2026-12-10 03:30", or just a date "2026-12-10" when the time is unknown); omit it for the latest run. Empty `programme` removes a label. '
            . 'The answer says which run it matched (start, length, kWh): tell the user, so they can correct it.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'plug'      => ['type' => 'string', 'description' => 'The plug: its name or the end of its id.'],
                'programme' => ['type' => 'string', 'description' => 'The programme name, e.g. "Cotton 30". Empty removes the label.'],
                'when'      => ['type' => 'string', 'description' => 'Local time the run started or was running, "YYYY-MM-DD HH:MM", or a date "YYYY-MM-DD". Omit for the latest run.'],
            ],
            'required' => ['plug', 'programme'],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        $userId = $this->owner?->resolve($userId)['owner_id'] ?? $userId;   // the plugs belong to the home
        $all = $this->plugs->plugs($userId);
        $key = PlugPower::match($all, (string) ($arguments['plug'] ?? ''));
        if ($key === null) {
            return ['labelled' => false, 'error' => 'No single plug matches that. Plugs: ' . ($all === [] ? 'none have reported yet' : implode(', ', array_map(static fn (array $p): string => $p['label'], $all))) . '.'];
        }
        $now  = time();
        $runs = PlugProfile::runs($this->plugs->readings($userId, $key, $now - 90 * 86400, $now));
        $zone = new \DateTimeZone(self::TZ);
        $fmt  = static fn (int $ts): string => (new \DateTimeImmutable('@' . $ts))->setTimezone($zone)->format('D j M H:i');
        $recent = static fn (array $rs): string => implode('; ', array_map(static fn (array $r): string => $fmt($r['start']) . ' (' . $r['minutes'] . ' min, ' . round($r['kwh'], 2) . ' kWh)', array_slice(array_reverse($rs), 0, 6)));
        if ($runs === []) {
            return ['labelled' => false, 'error' => 'No run of this appliance has been seen in the last 90 days (a run is at least 10 minutes above 15 W).'];
        }

        $when = trim((string) ($arguments['when'] ?? ''));
        $run  = null;
        if ($when === '') {
            $run = end($runs);
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $when) === 1) {
            $day = array_values(array_filter($runs, static fn (array $r): bool => (new \DateTimeImmutable('@' . $r['start']))->setTimezone($zone)->format('Y-m-d') === $when));
            if (count($day) === 1) {
                $run = $day[0];
            } elseif ($day !== []) {
                return ['labelled' => false, 'error' => 'More than one run started on ' . $when . ': ' . $recent($day) . '. Ask which one (give the time as "YYYY-MM-DD HH:MM").'];
            }
        } else {
            try {
                $t = (new \DateTimeImmutable($when, $zone))->getTimestamp();
            } catch (\Throwable) {
                return ['labelled' => false, 'error' => 'Could not read the time "' . $when . '". Use "YYYY-MM-DD HH:MM" (local time).'];
            }
            foreach ($runs as $r) {
                if ($r['start'] <= $t && $t <= $r['end']) {
                    $run = $r;   // it was running at that moment
                }
            }
            if ($run === null) {
                // A time a little BEFORE a run started ("13:30" for a run that started 13:33): the run starting nearest, within 90 minutes.
                $best = null;
                foreach ($runs as $r) {
                    $gap = abs($r['start'] - $t);
                    if ($gap <= 90 * 60 && ($best === null || $gap < abs($best['start'] - $t))) {
                        $best = $r;
                    }
                }
                $run = $best;
            }
            if ($run === null) {
                foreach ($runs as $r) {
                    if ($r['start'] <= $t && $t - $r['end'] <= 36 * 3600) {
                        $run = $r;   // the latest run that finished within a day and a half before
                    }
                }
            }
        }
        if ($run === null) {
            return ['labelled' => false, 'error' => 'No run matches that time. Recent runs: ' . $recent($runs) . '.'];
        }

        $name = trim((string) ($arguments['programme'] ?? ''));
        if (!$this->plugs->labelRun($userId, $key, (int) $run['start'], $name)) {
            return ['labelled' => false, 'error' => 'Could not save it (the run-label table is missing until the migration has been run).'];
        }

        return [
            'labelled'  => true,
            'plug'      => $key,
            'run'       => ['started' => $fmt((int) $run['start']), 'minutes' => $run['minutes'], 'kwh' => round((float) $run['kwh'], 2)],
            'programme' => $name === '' ? '(label removed)' : $name,
            'note'      => 'The run is now its own programme in get_plug_profile. Tell the user which run it matched.',
        ];
    }
}
