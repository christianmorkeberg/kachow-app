<?php

declare(strict_types=1);

namespace App\Tools;

use App\Data\HomeState;
use App\Data\UserSettings;
use App\Home\ConfirmDelivery;
use App\Home\PendingSets;
use App\Home\ThermostatConfirm;
use App\Home\ThermostatService;
use App\Support\AfterReply;
use App\Support\Thermostats;

/**
 * Tool: set a radiator thermostat's target temperature — "set the living room to 21", "turn the heating down to 17". The valve
 * (a Shelly BLU TRV) is reached through the home agent's "shelly" device, i.e. the BLU gateway on the home network.
 */
final class SetThermostat implements Tool
{
    /** How long to wait for a valve to confirm before answering "sent" (the command stays queued on the Pico, see HomeDeviceCall::executeSoft). */
    private const CONFIRM_WAIT_S = 4.0;

    /** A valve not heard for this many minutes is probably out of reach: the user is warned when sending to it. */
    private const QUIET_WARN_MIN = 30;

    public function __construct(private Tool $home, private UserSettings $settings, private ?HomeState $state = null)
    {
    }

    public function name(): string
    {
        return 'set_thermostat';
    }

    public function description(): string
    {
        return 'Sets the target temperature of one of the user\'s radiator thermostats (4–30 °C, half degrees): "set the living room to 21", "heating down to '
            . '17", Danish "sæt varmen i stuen til 21". Pass `thermostat` (its name or id, as in get_thermostats — call get_thermostats first if you do not know them) unless they have only one, and `temperature_c`. '
            . 'The valve can take a minute to confirm; a result of set="sent" means the command was delivered and will apply shortly — say it is sent and offer to check later with '
            . 'get_thermostats. "Turn it off" is a LOW target (e.g. 5 °C — frost protection), never a number outside 4–30.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'thermostat'    => ['type' => 'string', 'description' => 'The thermostat\'s name or id. Omit when there is only one.'],
                'temperature_c' => ['type' => 'number', 'description' => 'Target temperature in °C, 4–30.'],
            ],
            'required' => ['temperature_c'],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        $target = Thermostats::target($arguments['temperature_c'] ?? null);
        if ($target === null) {
            return ['error' => 'The target must be a number between ' . Thermostats::MIN_C . ' and ' . Thermostats::MAX_C . ' °C.'];
        }
        $all = Thermostats::parse($this->settings->get($userId, 'thermostats'));
        $t   = Thermostats::resolve($all, (string) ($arguments['thermostat'] ?? ''));
        if ($t === null) {
            return ['error' => 'Which thermostat? They are: ' . implode(', ', array_map(static fn (array $x): string => $x['name'], $all)) . '.'];
        }
        $call = ThermostatService::setCall($t['id'], $target);
        // A valve not heard for a long time is probably out of reach (flat battery, out of range): say so NOW instead of promising it will apply.
        $heard = (new ThermostatService($this->home, $this->settings, $this->state))->lastHeardMinutes($userId, $t['id']);
        $quiet = $heard !== null && $heard >= self::QUIET_WARN_MIN
            ? ' WARNING: this valve was last heard ' . $heard . ' minutes ago — it may be out of reach or have a flat battery, so tell the user it might not apply the change.' : '';
        // The Pico runs ONE command at a time and a sleepy valve takes 10+ s to confirm: wait only briefly, leave the command queued (it keeps for 3 min)
        // and answer "sent" — "all radiators to 15" then takes seconds, not 45 (report #66). Falls back to the full wait when the home call cannot do it.
        $res = $this->home instanceof HomeDeviceCall ? $this->home->executeSoft($call, $userId, self::CONFIRM_WAIT_S) : $this->home->execute($call, $userId);
        if (($res['queued'] ?? false) === true) {
            (new ThermostatService($this->home, $this->settings, $this->state))->noteTarget($userId, $t['id'], $target);
            $watching = $this->watchConfirmation($userId, $t['id'], $t['name'], $target);

            return [
                'set' => 'sent', 'thermostat' => $t['name'], 'target_c' => $target,
                'will_notify' => $watching,
                'note' => $quiet . ($watching
                    ? 'The command is queued for the valve, which has not confirmed yet — it sleeps between reports and applies it within a few minutes. ' . self::followUp($userId)
                    : 'The command is queued for the valve, which has not confirmed yet — it sleeps between reports and applies it within a minute or two. '
                        . 'Say it is sent (not that it failed) and offer to check with get_thermostats in a few minutes.'),
            ];
        }
        if (isset($res['error'])) {
            // A valve sleeps between its reports, so the gateway often holds the answer longer than the Pico waits. If the gateway
            // itself still answers, the command was delivered: it is sent, not failed.
            if (self::timedOut((string) $res['error'])) {
                $ping = $this->home->execute(['device' => 'shelly', 'method' => 'GET', 'path' => '/rpc/BluTrv.GetStatus?id=' . $t['id']], $userId);
                if (!isset($ping['error']) && !empty($ping['response']['paired'])) {
                    // Delivered but unconfirmed: follow it up like a queued one (it used to be forgotten here — nobody checked whether the valve ever applied it).
                    (new ThermostatService($this->home, $this->settings, $this->state))->noteTarget($userId, $t['id'], $target);
                    $watching = $this->watchConfirmation($userId, $t['id'], $t['name'], $target);

                    return [
                        'set' => 'sent', 'thermostat' => $t['name'], 'target_c' => $target, 'will_notify' => $watching,
                        'note' => $quiet . ($watching
                            ? 'The command is sent to the valve, but the valve has not confirmed yet — it sleeps between reports and applies it within a minute or two. ' . self::followUp($userId)
                            : 'The command is sent to the valve, but the valve has not confirmed yet — it sleeps between reports and applies it within a minute or two. '
                                . 'Say it is sent (not that it failed) and offer to check with get_thermostats in a few minutes.'),
                    ];
                }
            }

            return ['set' => false, 'thermostat' => $t['name'], 'error' => $res['error']];
        }
        if (($res['http_status'] ?? 200) >= 400 || isset($res['response']['error'])) {
            return ['set' => false, 'thermostat' => $t['name'], 'error' => 'The gateway refused it: ' . json_encode($res['response'] ?? $res, JSON_UNESCAPED_UNICODE)];
        }

        (new ThermostatService($this->home, $this->settings, $this->state))->noteTarget($userId, $t['id'], $target);

        return ['set' => true, 'thermostat' => $t['name'], 'target_c' => $target, 'note' => 'The valve moves to it within a minute or two. Say it is set in a few words.'];
    }

    /**
     * Remembers the sent target (PendingSets) so the user gets told when the valve has confirmed it, and — where the chat can release the connection early —
     * queues the watcher that polls for it (App\\Support\\AfterReply; all valves of one turn share ONE watcher). The gateway's script, when it is installed, settles
     * the same batch by itself, whichever is first. False when nothing can follow up, so the model must not promise a notification.
     */
    private function watchConfirmation(int $userId, int $id, string $name, float $target): bool
    {
        $service = new ThermostatService($this->home, $this->settings, $this->state);
        if ($this->state === null) {
            return false;
        }
        // The batch is ALWAYS registered: the gateway's script, the watcher after this reply and the per-minute safety net (bin/thermostat-watch-cron.php) all work from it.
        // The user is only promised a follow-up when one of them can actually run.
        $hook    = $service->hookActive($userId);
        $alive   = $hook || AfterReply::enabled() || $service->watcherAlive($userId);
        $ctx = AfterReply::context();
        (new PendingSets($this->state))->add($userId, ['id' => $id, 'name' => $name, 'target' => $target], isset($ctx['conversation_id']) ? (int) $ctx['conversation_id'] : null, (bool) ($ctx['danish'] ?? false), null, \App\Support\CallOrigin::isVoice(), self::confirmationOff($userId));
        if (AfterReply::enabled()) {
            $home  = $this->home;
            $set   = $this->settings;
            $state = $this->state;
            AfterReply::collect('thermostat_confirm', ['id' => $id], static function (array $items, array $c) use ($userId, $home, $set, $state): void {
                $svc = new ThermostatService($home, $set, $state);
                (new ThermostatConfirm(
                    new PendingSets($state),
                    $userId,
                    static fn (int $valve): ?float => $svc->targetOf($userId, $valve),
                    new ConfirmDelivery($userId),
                    static function (int $s): void { sleep($s); },
                    static fn (): int => time(),
                    static fn (int $valve, float $t): bool => $svc->resend($userId, $valve, $t)
                ))->run(ThermostatConfirm::DEADLINE_S);
            }, ThermostatConfirm::DEADLINE_S);
        }

        return $alive;
    }

    /** What the model tells the user about the follow-up: a note when the valves have confirmed, or — with that note switched off — only a message if one does not. */
    private static function followUp(int $userId): string
    {
        return self::confirmationOff($userId)
            ? 'The user has switched the "radiators have confirmed" note off: they hear from Kachow only if a valve does NOT confirm. Say in one short line that it is sent and that you will only '
                . 'let them know if it fails — do not offer to check later.'
            : 'The user gets a notification automatically as soon as the valves have confirmed (or if one does not). Say in one short line that it is sent and that you will let them know '
                . 'when it is done — do not offer to check later.';
    }

    /** The person switched the "radiators have confirmed" note off. False when it cannot be read (no database): the default is to tell them. */
    private static function confirmationOff(int $userId): bool
    {
        try {
            return !(new \App\Data\NotificationPrefs())->isEnabled($userId, \App\Notify\NotificationTypes::THERMOSTAT_CONFIRMED);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function timedOut(string $error): bool
    {
        return stripos($error, 'ETIMEDOUT') !== false || stripos($error, 'timed out') !== false || stripos($error, 'No answer from the home agent') !== false;
    }
}
