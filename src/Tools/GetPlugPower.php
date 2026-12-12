<?php

declare(strict_types=1);

namespace App\Tools;

use App\Energy\PowerPrices;
use App\Home\PlugPower;

/**
 * Tool: how much power the user's Shelly smart plugs draw — right now and over today / yesterday / the last 7 or 30 days (kWh, and the cost at the hourly all-in price).
 * Read-only; renders the 'plug_power' card.
 */
final class GetPlugPower implements Tool
{
    public function __construct(private PlugPower $plugs, private ?PowerPrices $prices = null, private ?\App\Home\PlugOwner $owner = null)
    {
    }

    public function name(): string
    {
        return 'get_plug_power';
    }

    public function description(): string
    {
        return 'Power use of the user\'s smart plugs (Shelly): what each plug draws right now (watts) and how much it used over a period (kWh and the cost in kr at the hourly electricity price) — '
            . '"how much does the dryer use", "what is the freezer plug drawing", "power use this week". `period`: today (default), yesterday, week or month. `plug` narrows it to one (its name or the end of its id). '
            . 'The plugs name themselves "Plug 1a2b" until the user names them (name_plug). If there are no readings yet, say the plugs need the script (get_plug_script).';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'period' => ['type' => 'string', 'enum' => ['today', 'yesterday', 'week', 'month'], 'description' => 'Default today.'],
                'plug'   => ['type' => 'string', 'description' => 'One plug: its name or the end of its id. Omit for all. With one plug the answer also has its last-30-days statistics (uses per day, kWh and kr per use, standby draw).'],
            ],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        $userId = $this->owner?->resolve($userId)['owner_id'] ?? $userId;   // a household member without plugs of their own sees the shared ones (read only)
        $period = in_array($arguments['period'] ?? '', ['today', 'yesterday', 'week', 'month'], true) ? (string) $arguments['period'] : 'today';
        $priceFor = $this->prices === null ? null : fn (\DateTimeImmutable $from, \DateTimeImmutable $to): array => \App\Home\PlugPrices::map($this->prices->forUser($userId), $from, $to);
        $card = $this->plugs->card($userId, $period, $priceFor);
        $stats = null;
        if (($arguments['plug'] ?? '') !== '' && $card['plugs'] !== []) {
            $key = PlugPower::match($card['plugs'], (string) $arguments['plug']);
            if ($key === null) {
                return ['error' => 'No single plug matches "' . $arguments['plug'] . '". Plugs: ' . implode(', ', array_map(static fn (array $p): string => $p['label'], $card['plugs'])) . '.'];
            }
            $card['plugs'] = array_values(array_filter($card['plugs'], static fn (array $p): bool => $p['plug'] === $key));
            $card['total_kwh'] = $card['plugs'][0]['kwh'];
            $card['total_cost'] = $card['plugs'][0]['cost'];
            $card['live_watts'] = $card['plugs'][0]['age_s'] < 600 && $card['plugs'][0]['on'] !== false ? $card['plugs'][0]['watts'] : 0.0;
            $stats = $this->plugs->stats($userId, $key, $priceFor);   // one plug asked for: also its last-30-days statistics (uses, standby, when it is used)
        }
        if ($card['setup'] !== null) {
            return ['plugs' => [], 'note' => $card['setup'] === 'no_tables'
                ? 'Plug monitoring is not set up on the server yet (the plug_power migration has not been run).'
                : 'No plug has reported yet. The script (get_plug_script) must be installed on each plug.', '_render' => $card];
        }

        return [
            'period'      => $card['title'],
            'total_kwh'   => $card['total_kwh'],
            'total_cost_kr' => $card['total_cost'],
            'watts_now_all' => $card['live_watts'],
            'plugs'       => array_map(static fn (array $p): array => [
                'name' => $p['label'], 'id' => $p['plug'], 'watts_now' => $p['watts'], 'on' => $p['on'], 'last_report_seconds_ago' => $p['age_s'],
                'kwh' => $p['kwh'], 'cost_kr' => $p['cost'],
            ], $card['plugs']),
            'last_30_days' => $stats === null || !($stats['has_data'] ?? false) ? null : [
                'kwh' => $stats['kwh'], 'cost_kr' => $stats['kr'], 'per_day_kwh' => $stats['per_day_kwh'], 'month_kwh' => $stats['month_kwh'], 'month_cost_kr' => $stats['month_kr'],
                'uses_per_day' => $stats['uses']['per_day'], 'kwh_per_use' => $stats['uses']['kwh_each'], 'cost_kr_per_use' => $stats['uses']['kr_each'], 'use_minutes' => $stats['uses']['minutes'],
                'standby_watts' => $stats['standby']['watts'], 'standby_month_cost_kr' => $stats['standby']['month_kr'],
            ],
            'note'        => 'Cost uses the all-in hourly price incl. VAT; null when prices were unavailable for part of the period. A plug that has not reported for several minutes may be offline.',
            '_render'     => $card,
        ];
    }
}
