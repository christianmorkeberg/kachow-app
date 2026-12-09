<?php

declare(strict_types=1);

namespace App\Tools;

use App\Energy\PowerPrices;
use App\Home\PlugPower;
use App\Home\PlugPrices;
use App\Home\PlugProfile;

/**
 * Tool: the typical power profile of the user's white goods (dryer, washer, dishwasher …), from the runs seen on their smart plugs, mapped onto the hourly electricity
 * price — what a run costs if started now or at each hour ahead, and when it would be cheapest. Read-only; renders the 'plug_profile' card.
 */
final class GetPlugProfile implements Tool
{
    public function __construct(private PlugPower $plugs, private ?PowerPrices $prices = null)
    {
    }

    public function name(): string
    {
        return 'get_plug_profile';
    }

    public function description(): string
    {
        return 'The typical power profile of the user\'s appliances on smart plugs (tumble dryer, washing machine, dishwasher …): how long a run lasts, its energy (kWh), its peak and the curve over time, '
            . 'averaged over the runs seen — and what one run costs if it starts now or at each hour ahead with the hourly electricity price, and the cheapest start. Use for "what does the dryer use per run", '
            . '"when is the cheapest time to run the washer", "how much would I save by waiting". `plug` narrows to one (its name); `days` how far back to look (default 30). '
            . 'Needs a few runs per appliance to mean much; say how many runs it is based on. Always-on plugs (freezer) have no runs and are left out.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'plug' => ['type' => 'string', 'description' => 'One plug: its name or the end of its id. Omit for all.'],
                'days' => ['type' => 'integer', 'description' => 'How many days back to look, 7–90 (default 30).'],
                'finish_by' => ['type' => 'string', 'description' => 'A deadline for planning: the run must be DONE by then — "HH:MM" (next time that is on the clock) or "YYYY-MM-DD HH:MM", local. Gives the cheapest start that makes it.'],
            ],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        $days = max(7, min(90, (int) ($arguments['days'] ?? 30)));
        $all  = $this->plugs->plugs($userId);
        if ($all === []) {
            return ['plugs' => [], 'note' => 'No plug has reported yet (get_plug_script explains the setup).'];
        }
        $use = $all;
        if (($arguments['plug'] ?? '') !== '') {
            $key = PlugPower::match($all, (string) $arguments['plug']);
            if ($key === null) {
                return ['error' => 'No single plug matches "' . $arguments['plug'] . '". Plugs: ' . implode(', ', array_map(static fn (array $p): string => $p['label'], $all)) . '.'];
            }
            $use = array_values(array_filter($all, static fn (array $p): bool => $p['plug'] === $key));
        }
        $now = time();
        $by  = [];
        foreach ($use as $p) {
            $by[$p['plug']] = $this->plugs->readings($userId, $p['plug'], $now - $days * 86400, $now);
        }
        $prices = [];
        if ($this->prices !== null) {
            try {
                $from   = (new \DateTimeImmutable('@' . (int) (floor($now / 3600) * 3600)));
                $prices = PlugPrices::map($this->prices, $from, $from->modify('+2 days'));
            } catch (\Throwable) {
                $prices = [];
            }
        }
        $finishBy = null;
        $fbRaw = trim((string) ($arguments['finish_by'] ?? ''));
        if ($fbRaw !== '') {
            $tz  = new \DateTimeZone(PlugPower::TZ);
            $nowL = new \DateTimeImmutable('@' . $now);
            $nowL = $nowL->setTimezone($tz);
            if (preg_match('/^(\d{1,2})[:.](\d{2})$/', $fbRaw, $m) === 1) {
                $t = $nowL->setTime((int) $m[1], (int) $m[2]);
                $finishBy = ($t <= $nowL ? $t->modify('+1 day') : $t)->getTimestamp();
            } else {
                $d = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', str_replace('T', ' ', $fbRaw), $tz);
                if ($d === false) {
                    return ['error' => 'finish_by must be "HH:MM" or "YYYY-MM-DD HH:MM".'];
                }
                $finishBy = $d->getTimestamp();
            }
        }
        $card = PlugProfile::card($use, $by, $prices, $now, $days, $finishBy);
        if ($card['plugs'] === []) {
            return ['plugs' => [], 'note' => 'No appliance runs found in the last ' . $days . ' days yet (a run = at least 10 minutes above 15 W; a plug that is always on, like a freezer, has none).', '_render' => $card];
        }

        return [
            'based_on_days' => $days,
            'plugs' => array_map(static fn (array $c): array => [
                'name' => $c['label'], 'runs' => $c['runs'], 'typical_minutes' => $c['typical_min'], 'typical_kwh' => $c['kwh'], 'median_run_kwh' => $c['kwh_median'], 'peak_w' => $c['peak_w'],
                'cost_if_started_now_kr' => $c['now_cost'],
                'cheapest_start' => $c['best'] === null ? null : ['at' => $c['best']['at'], 'cost_kr' => $c['best']['cost'], 'saving_vs_now_pct' => $c['best']['saving_pct']],
                'plan_for_deadline' => $c['plan'] === null ? null : ($c['plan']['start'] === null
                    ? ['finish_by' => $c['plan']['finish_by'], 'result' => 'no start fits: the run would reach past the published prices or the deadline is too soon']
                    : ['finish_by' => $c['plan']['finish_by'], 'start_at' => $c['plan']['start']['at'], 'ends' => $c['plan']['start']['ends'], 'cost_kr' => $c['plan']['start']['cost'], 'saving_vs_now_pct' => $c['plan']['start']['saving_pct']]),
            ], $card['plugs']),
            'note' => 'Costs use the all-in hourly price incl. VAT for the published hours (up to about tomorrow evening); starts whose run reaches unpublished prices are left out. Few runs = a rough profile.',
            '_render' => $card,
        ];
    }
}
