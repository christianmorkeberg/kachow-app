<?php

declare(strict_types=1);

namespace App\Home;

/**
 * "Your washer is done": for every person who asked (notify_when_done), looks at the latest run of that plug and, once it has been over (under 15 W for WAIT_S), sends one push with
 * the programme, the length, the energy and the cost. A run is announced once (claimDone), never one that ended before the person asked or hours ago.
 */
final class PlugDone
{
    /** How long under RUN_W before a run counts as finished: the same pause a washer is allowed inside one run (PlugProfile::GAP_S). */
    public const WAIT_S = PlugProfile::GAP_S;
    /** A finished run older than this is not announced any more (the job was not running, or the push service was down). */
    public const FRESH_S = 3 * 3600;

    /**
     * @param callable(int,string,string,string):void $send (user id, title, body, url)
     * @param (callable(int,\DateTimeImmutable,\DateTimeImmutable):array<int,float>)|null $priceFor kr/kWh by UTC hour for [from, to) for the plugs' owner (user id first)
     */
    public function __construct(private PlugPower $plugs, private PlugOwner $owner, private $send, private $priceFor = null)
    {
    }

    /** @return array{checked:int, sent:int} */
    public function run(int $now): array
    {
        $checked = 0;
        $sent    = 0;
        $cache   = [];
        foreach ($this->plugs->doneSubscriptions() as $sub) {
            $checked++;
            $ownerId = $this->owner->resolve($sub['user_id'])['owner_id'];
            $ck = $ownerId . '|' . $sub['plug'];
            $cache[$ck] ??= PlugProfile::runs($this->plugs->readings($ownerId, $sub['plug'], $now - 12 * 3600, $now));
            $runs = $cache[$ck];
            if ($runs === []) {
                continue;
            }
            $run = end($runs);
            if (self::verdict($run, $sub, $now) !== 'due') {
                continue;
            }
            if (!$this->plugs->claimDone($sub['user_id'], $sub['plug'], (int) $run['start'])) {
                continue;
            }
            [$title, $body] = $this->message($ownerId, $sub['plug'], $run);
            try {
                ($this->send)($sub['user_id'], $title, $body, '/?card=plug_profile');
                $sent++;
            } catch (\Throwable $e) {
                error_log('plug-done: ' . $e->getMessage());
            }
        }

        return ['checked' => $checked, 'sent' => $sent];
    }

    /**
     * What became of a person's latest run of a plug: 'no_run', 'before_request' (it ended before they asked: never announced), 'announced' (already sent),
     * 'waiting' (not over yet / the quiet period is still running), 'too_old' (over FRESH_S ago) or 'due' (over and not yet sent: the job sends it on its next pass).
     * The job and the notify_when_done tool both read it, so what the assistant says is what the job will do.
     *
     * @param array<string,mixed>|null $run the latest run (PlugProfile::runs), or null
     * @param array{since:int, notified:?int} $sub
     */
    public static function verdict(?array $run, array $sub, int $now): string
    {
        if ($run === null) {
            return 'no_run';
        }
        if ($run['end'] <= $sub['since']) {
            return 'before_request';
        }
        if ($sub['notified'] !== null && $run['start'] <= $sub['notified']) {
            return 'announced';
        }
        $doneAt = $run['end'] + self::WAIT_S;
        if ($now < $doneAt) {
            return 'waiting';
        }

        return $now - $doneAt > self::FRESH_S ? 'too_old' : 'due';
    }

    /**
     * @param array<string,mixed> $run
     *
     * @return array{0:string, 1:string}
     */
    private function message(int $ownerId, string $plug, array $run): array
    {
        $label = 'Plug ' . substr($plug, -4);
        foreach ($this->plugs->plugs($ownerId) as $p) {
            if ($p['plug'] === $plug) {
                $label = (string) $p['label'];
            }
        }
        $name = $this->plugs->runLabels($ownerId)[$plug][(int) $run['start']] ?? null;
        $name ??= PlugProfile::savedName(['minutes' => (int) $run['minutes'], 'kwh' => (float) $run['kwh']], $this->plugs->programmeNames($ownerId)[$plug] ?? [], [])['name'] ?? null;
        $min   = (int) $run['minutes'];
        $parts = [];
        if ($name !== null) {
            $parts[] = $name;
        }
        $parts[] = $min >= 60 ? intdiv($min, 60) . 'h' . ($min % 60 ? ' ' . ($min % 60) . 'm' : '') : $min . 'm';
        $kwh = (float) $run['kwh'];
        $parts[] = $kwh > 0 && $kwh < 0.01 ? round($kwh * 1000) . ' Wh' : number_format($kwh, 2, '.', '') . ' kWh';
        if ($this->priceFor !== null) {
            try {
                $from   = new \DateTimeImmutable('@' . (int) (floor($run['start'] / 3600) * 3600));
                $to     = new \DateTimeImmutable('@' . (int) (ceil($run['end'] / 3600) * 3600 + 3600));
                $prices = ($this->priceFor)($ownerId, $from, $to);
                $cost   = PlugProfile::runCostAt($run, (int) $run['start'], $prices);
                if ($cost !== null) {
                    $parts[] = number_format($cost, 2, '.', '') . ' kr';
                }
            } catch (\Throwable) {
                // no price: the push goes without it
            }
        }

        return [$label . ' is done', implode(' · ', $parts)];
    }
}
