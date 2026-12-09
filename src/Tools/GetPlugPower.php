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
    public function __construct(private PlugPower $plugs, private ?PowerPrices $prices = null)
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
                'plug'   => ['type' => 'string', 'description' => 'One plug: its name or the end of its id. Omit for all.'],
            ],
        ];
    }

    /**
     * kr/kWh by UTC hour for [from, to). The open card re-reads every few seconds, so the prices (3 calls to Energi Data Service) are kept for 10 minutes in a
     * temp file — refetched sooner when the cached ones stop short of the hour being asked about. One retry on a timeout; a failure is logged.
     *
     * @return array<int,float>
     */
    private function priceMap(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $file = sys_get_temp_dir() . '/kachow-plug-prices-' . md5($from->format('c')) . '.json';
        $needTs = (int) (floor($to->getTimestamp() / 3600) * 3600);
        $cached = is_file($file) && time() - (int) filemtime($file) < 600 ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($cached) && $cached !== [] && max(array_map('intval', array_keys($cached))) >= $needTs) {
            return array_map('floatval', array_combine(array_map('intval', array_keys($cached)), array_values($cached)));
        }
        for ($try = 1; ; $try++) {
            try {
                $res = $this->prices->hours($from, $to);
                break;
            } catch (\Throwable $e) {
                if ($try >= 2) {
                    error_log('get_plug_power: prices unavailable: ' . $e->getMessage());
                    throw $e;
                }
                usleep(400000);
            }
        }
        $map = [];
        foreach ($res['hours'] as $h) {
            $map[(int) $h['ts']] = (float) $h['total'];
        }
        if ($map !== []) {
            @file_put_contents($file, json_encode($map), LOCK_EX);
        }

        return $map;
    }

    public function execute(array $arguments, int $userId): array
    {
        $period = in_array($arguments['period'] ?? '', ['today', 'yesterday', 'week', 'month'], true) ? (string) $arguments['period'] : 'today';
        $priceFor = $this->prices === null ? null : fn (\DateTimeImmutable $from, \DateTimeImmutable $to): array => $this->priceMap($from, $to);
        $card = $this->plugs->card($userId, $period, $priceFor);
        if (($arguments['plug'] ?? '') !== '' && $card['plugs'] !== []) {
            $key = PlugPower::match($card['plugs'], (string) $arguments['plug']);
            if ($key === null) {
                return ['error' => 'No single plug matches "' . $arguments['plug'] . '". Plugs: ' . implode(', ', array_map(static fn (array $p): string => $p['label'], $card['plugs'])) . '.'];
            }
            $card['plugs'] = array_values(array_filter($card['plugs'], static fn (array $p): bool => $p['plug'] === $key));
            $card['total_kwh'] = $card['plugs'][0]['kwh'];
            $card['total_cost'] = $card['plugs'][0]['cost'];
            $card['live_watts'] = $card['plugs'][0]['age_s'] < 600 && $card['plugs'][0]['on'] !== false ? $card['plugs'][0]['watts'] : 0.0;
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
            'note'        => 'Cost uses the all-in hourly price incl. VAT; null when prices were unavailable for part of the period. A plug that has not reported for several minutes may be offline.',
            '_render'     => $card,
        ];
    }
}
