<?php

declare(strict_types=1);

namespace App\Tools;

use App\Data\NotificationHistory;
use App\Data\NotificationPrefs;
use App\Home\PlugDone;
use App\Home\PlugPower;
use App\Home\PlugProfile;
use App\Notify\NotificationTypes;
use DateTimeImmutable;
use DateTimeZone;

/** Tool: a push to the person asking when a run of an appliance on a smart plug has finished ("let me know when the washer is done"). Per person and plug. */
final class NotifyWhenDone implements Tool
{
    /** @param (callable():int)|null $clock unix time (tests) */
    public function __construct(private PlugPower $plugs, private ?\App\Home\PlugOwner $owner = null, private ?NotificationPrefs $prefs = null, private $clock = null, private ?NotificationHistory $history = null)
    {
    }

    public function name(): string
    {
        return 'notify_when_done';
    }

    public function description(): string
    {
        return 'Turns a push notification on or off for ONE appliance on a smart plug (washer, dryer, dishwasher …): the person asking gets "<appliance> is done" with the programme, length, energy and cost when its run has finished. '
            . 'Use for "let me know when the washer is done", "notify me when the dryer finishes", "stop telling me about the dishwasher". It is per person: it only notifies the one who asks (the other people in the home ask for themselves). '
            . 'A run counts as finished when the plug has drawn under 15 W for 10 minutes, so the push comes about 10 minutes after it stops; only appliances with runs (at least 10 minutes above 15 W) can be announced. '
            . '`plug` the appliance (name or end of id), `enabled` true (default) or false. Without `plug` it lists what this person is notified about AND, per appliance, `status`: when its last run ended, when the person asked, and what happens to that run '
            . '(`state`: waiting / announced / before_request / too_old / due / no_run, with a plain `meaning`). For "why did I not get a notification?" or "is it coming?" call it without `plug` and answer ONLY from `status` — '
            . 'never say a push is on its way unless the state is `waiting` (then give `push_at`), and never guess when a run ended.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'plug'    => ['type' => 'string', 'description' => 'The plug: its name or the end of its id. Omit to list what is turned on.'],
                'enabled' => ['type' => 'boolean', 'description' => 'true (default) = notify when done; false = stop.'],
            ],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        $ownerId = $this->owner?->resolve($userId)['owner_id'] ?? $userId;   // the plugs belong to the home; the subscription is the asking person's own
        $all     = $this->plugs->plugs($ownerId);
        $labelOf = static function (string $plug) use ($all): string {
            foreach ($all as $p) {
                if ($p['plug'] === $plug) {
                    return (string) $p['label'];
                }
            }

            return $plug;
        };
        $listing = fn (): array => array_map(fn (array $s): string => $labelOf($s['plug']), $this->plugs->doneSubscriptions($userId));

        $what = trim((string) ($arguments['plug'] ?? ''));
        if ($what === '') {
            $subs = $this->plugs->doneSubscriptions($userId);

            return ['notified_about' => $listing(), 'note' => $subs === [] ? 'No appliance is turned on for this person. Ask which one (name_plug names them).' : 'These appliances send this person a push when a run is done.']
                + ($subs === [] ? [] : ['status' => array_map(fn (array $s): array => $this->report($ownerId, $userId, $s, $labelOf($s['plug'])), $subs)] + $this->typeNote($userId));
        }
        $key = PlugPower::match($all, $what);
        if ($key === null) {
            return ['set' => false, 'error' => 'No single plug matches that. Plugs: ' . ($all === [] ? 'none have reported yet' : implode(', ', array_map(static fn (array $p): string => $p['label'], $all))) . '.'];
        }
        $on = !array_key_exists('enabled', $arguments) || filter_var($arguments['enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
        if (!$this->plugs->doneSubscribe($userId, $key, $on)) {
            return ['set' => false, 'error' => 'Could not save it (the notification table is missing until the migration has been run).'];
        }

        $mine = $on ? array_values(array_filter($this->plugs->doneSubscriptions($userId), static fn (array $s): bool => $s['plug'] === $key)) : [];

        return [
            'set'            => true,
            'appliance'      => $labelOf($key),
            'notify'         => $on,
            'notified_about' => $listing(),
            'status'         => $mine === [] ? null : $this->report($ownerId, $userId, $mine[0], $labelOf($key)),
            'note'           => $on
                ? 'This person gets a push about 10 minutes after a run of this appliance ends (under 15 W for 10 minutes). Runs that ended before now are not announced. The "Appliance is done" notification type must be on in their notification settings.'
                : 'No more pushes about this appliance for this person.',
        ];
    }

    /** When the newest "<appliance> is done" push was recorded for this person (local, "H:i"), or null when unknown. */
    private function sentAt(int $userId, string $label): ?string
    {
        try {
            foreach ($this->history?->list($userId, 30) ?? [] as $e) {
                if ($e['type'] === NotificationTypes::PLUG_DONE && $e['title'] === $label . ' is done') {
                    $d = new DateTimeImmutable($e['at']);   // stored in the session zone (see NotificationHistory::list)

                    return $d->format('H:i');
                }
            }
        } catch (\Throwable) {
            // no history: the push is still said to have been sent
        }

        return null;
    }

    /** @return array<string, mixed> empty, or a warning when this person has switched the "Appliance is done" notification type off */
    private function typeNote(int $userId): array
    {
        if ($this->prefs === null) {
            return [];
        }
        try {
            if (!$this->prefs->isEnabled($userId, NotificationTypes::PLUG_DONE)) {
                return ['warning' => 'The notification type "Appliance is done" is switched OFF in this person\'s notification settings, so no push will be sent until it is turned on.'];
            }
        } catch (\Throwable) {
            // unknown: say nothing
        }

        return [];
    }

    /**
     * Where the latest run of this plug stands for this person's subscription, in local time and plain words.
     *
     * @param array{plug:string, since:int, notified:?int} $sub
     *
     * @return array<string, mixed>
     */
    private function report(int $ownerId, int $userId, array $sub, string $label): array
    {
        $now  = $this->clock !== null ? (int) ($this->clock)() : time();
        $runs = PlugProfile::runs($this->plugs->readings($ownerId, $sub['plug'], $now - 12 * 3600, $now));
        $run  = $runs === [] ? null : end($runs);
        $tz   = new DateTimeZone(PlugPower::TZ);
        $hm   = static fn (int $ts): string => (new DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('H:i');
        $day  = static fn (int $ts): string => (new DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('Y-m-d');
        $asked = ($day($sub['since']) === $day($now) ? '' : $day($sub['since']) . ' ') . $hm($sub['since']);
        $state = PlugDone::verdict($run, $sub, $now);
        $sentAt = $state === 'announced' ? $this->sentAt($userId, $label) : null;
        $meaning = match ($state) {
            'no_run'         => 'No run in the last 12 hours, so there is nothing to announce yet.',
            'before_request' => 'The last run ended at ' . $hm((int) $run['end']) . ', BEFORE the person asked for the push (at ' . $asked . '), so that run is never announced. The next run will be.',
            'announced'      => 'The push for the run that ended at ' . ($run !== null ? $hm((int) $run['end']) : '') . ' HAS ALREADY BEEN SENT' . ($sentAt !== null ? ' (at ' . $sentAt . ')' : '') . ' — it is not still coming. '
                . 'It is also in the notification list (the bell), so the person can read it there if they missed it.',
            'waiting'        => 'The plug last drew power at ' . ($run !== null ? $hm((int) $run['end']) : '') . '; the push comes after ' . (PlugDone::WAIT_S / 60) . ' quiet minutes, at about ' . ($run !== null ? $hm((int) $run['end'] + PlugDone::WAIT_S) : '') . '.',
            'too_old'        => 'The last run ended at ' . ($run !== null ? $hm((int) $run['end']) : '') . ', more than ' . (PlugDone::FRESH_S / 3600) . ' hours ago, so it is no longer announced.',
            default          => 'The run is over and the push is due but has not been sent: the job that sends it (every minute) is not picking it up. Do NOT promise it will arrive; tell the person it needs the owner to look at.',
        };

        return [
            'appliance' => $label,
            'asked_at'  => $asked,
            'last_run'  => $run === null ? null : ['start' => $hm((int) $run['start']), 'last_power' => $hm((int) $run['end']), 'minutes' => (int) $run['minutes'], 'kwh' => round((float) $run['kwh'], 2)],
            'state'     => $state,
            'push_at'   => $state === 'waiting' && $run !== null ? $hm((int) $run['end'] + PlugDone::WAIT_S) : null,
            'meaning'   => $meaning,
        ];
    }
}
