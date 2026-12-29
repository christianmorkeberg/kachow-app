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
    public function __construct(private PlugPower $plugs, private ?PowerPrices $prices = null, private ?\App\Home\PlugOwner $owner = null, private ?\App\Energy\SpotForecast $forecast = null)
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
            . 'Each appliance is split into PROGRAMMES (runs of similar length and energy, e.g. a long and a short dryer run), called "Programme 1, 2 …" until the user names them (name_programme; label_run when they say which programme ONE run was); the answer lists them separately. Needs a few runs per appliance to mean much; say how many runs it is based on. Always-on plugs (freezer) have no runs and are left out.';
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
        $userId = $this->owner?->resolve($userId)['owner_id'] ?? $userId;   // a household member without plugs of their own sees the shared ones (read only)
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
        $pricesError = null;
        if ($this->prices !== null) {
            try {
                $from   = (new \DateTimeImmutable('@' . (int) (floor(($now - $days * 86400) / 3600) * 3600)));
                $prices = PlugPrices::map($this->prices->forUser($userId), $from, (new \DateTimeImmutable('@' . (int) (floor($now / 3600) * 3600)))->modify('+2 days'));
            } catch (\Throwable $e) {
                $prices = [];
                $pricesError = mb_substr($e->getMessage(), 0, 160);
            }
        }
        if ($this->prices !== null && $pricesError === null) {
            if ($prices === []) {
                $pricesError = 'the price service returned no prices';
            } elseif (max(array_keys($prices)) < $now) {
                $pricesError = 'the prices end ' . gmdate('j M H:i', (int) max(array_keys($prices))) . ' UTC, before now';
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
        // The hours the published prices do not reach yet (tomorrow before ~13:00) as a forecast, up to tomorrow midnight: drawn dashed and lighter, and also used to find the cheapest start (flagged `fc`).
        // Six hours past tomorrow midnight too, so a run that starts before midnight can be priced to its end (the chart and the start times stop at midnight).
        $fcList = $this->prices !== null && $pricesError === null ? PlugPrices::forecast($this->prices->forUser($userId), $this->forecast, $prices, $now, 6) : [];
        $fcMap  = [];
        foreach ($fcList as [$fts, $fkr]) {
            $fcMap[$fts] = $fkr;
        }
        $card = PlugProfile::card($use, $by, $prices, $now, $days, $finishBy, $this->plugs->programmeNames($userId), 'Europe/Copenhagen', $this->plugs->runLabels($userId), $fcMap);
        // The price line's detail: every quarter (the exact price under a finger) and the average of the same quarter of the day over the last 30 days (the context for it).
        $qc = $this->prices !== null && $pricesError === null ? PlugPrices::quarterContext($this->prices->forUser($userId), $now) : ['quarters' => [], 'avg' => []];
        $card['price_quarters'] = $qc['quarters'];
        $card['price_avg']      = $qc['avg'];
        $chartEnd = PlugPrices::chartEnd($now);
        $card['price_forecast'] = array_values(array_filter($fcList, static fn (array $r): bool => $r[0] < $chartEnd));
        $card['prices_error'] = $pricesError;   // why there are no prices (shown on the card, so a failing price service is visible and not just "not available")
        // The merged 'Plugs' card also shows what the plugs use right now: today's consumption card rides along (the card's live circle and its consumption view start from it).
        $priceFor = $this->prices === null ? null : fn (\DateTimeImmutable $from, \DateTimeImmutable $to): array => PlugPrices::map($this->prices->forUser($userId), $from, $to);
        try {
            $card['use'] = $this->plugs->card($userId, 'today', $priceFor);
        } catch (\Throwable) {
            $card['use'] = null;
        }
        if ($card['plugs'] === []) {
            return ['plugs' => [], 'note' => 'No appliance runs found in the last ' . $days . ' days yet (a run = at least 10 minutes above 15 W; a plug that is always on, like a freezer, has none).', '_render' => $card];
        }

        $out = [];
        foreach ($card['plugs'] as $c) {
            foreach ($c['programmes'] as $g) {
                $out[] = [
                    'appliance' => $c['label'], 'programme' => $g['label'], 'programme_number' => $g['n'], 'named' => $g['name'] !== null, 'runs' => $g['runs'],
                    'typical_minutes' => $g['typical_min'], 'typical_kwh' => $g['kwh'], 'median_run_kwh' => $g['kwh_median'], 'peak_w' => $g['peak_w'],
                    'cost_if_started_now_kr' => $g['now_cost'],
                    'cheapest_start' => $g['best'] === null ? null : ['at' => $g['best']['at'], 'cost_kr' => $g['best']['cost'], 'saving_vs_now_pct' => $g['best']['saving_pct']] + (!empty($g['best']['fc']) ? ['estimate_from_forecast' => true] : []),
                    'plan_for_deadline' => $g['plan'] === null ? null : ($g['plan']['start'] === null
                        ? ['finish_by' => $g['plan']['finish_by'], 'result' => 'no start fits: the run would reach past the published prices or the deadline is too soon']
                        : ['finish_by' => $g['plan']['finish_by'], 'start_at' => $g['plan']['start']['at'], 'ends' => $g['plan']['start']['ends'], 'cost_kr' => $g['plan']['start']['cost'], 'saving_vs_now_pct' => $g['plan']['start']['saving_pct']] + (!empty($g['plan']['start']['fc']) ? ['estimate_from_forecast' => true] : [])),
                ];
            }
        }

        return [
            'based_on_days' => $days,
            'programmes' => $out,
            'note' => 'Costs use the all-in hourly price incl. VAT for the published hours (up to about tomorrow evening); before ~13:00 the hours not published yet use a price FORECAST up to tomorrow midnight, and a start that depends on it is marked estimate_from_forecast (say "around" and that it is a forecast; the real price is known after ~13:00). Starts reaching past the forecast are left out. Few runs = a rough profile.',
            '_render' => $card,
        ];
    }
}
