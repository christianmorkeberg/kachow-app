<?php

declare(strict_types=1);

namespace App\Energy;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * The spot-price FORECAST for one bidding zone from spotforecast.eu (covers about 72 hours ahead, so also the hours the day-ahead auction has not published yet — it
 * publishes around 13:00). Energy only, in EUR/MWh; PowerPrices::forecastAllIn turns it into the same all-in kr/kWh as the published prices. The API token is read
 * from the environment variable SPOT_FORECAST_EU_API_TOKEN (never from code). The answer is kept an hour in a temp file (a stale copy up to 12 h when the service fails).
 */
final class SpotForecast
{
    public const BASE = 'https://api.spotforecast.eu/v1';

    /** @var callable(string, list<string>): array{0:int,1:string} */
    private $transport;

    public function __construct(private string $token, private string $zone = 'DK2', ?callable $transport = null, private ?string $cacheDir = null)
    {
        $this->transport = $transport ?? [$this, 'curlGet'];
    }

    /** null when no token is configured (then the plug card simply has no forecast). */
    public static function fromEnv(): ?self
    {
        $token = trim((string) ($_ENV['SPOT_FORECAST_EU_API_TOKEN'] ?? getenv('SPOT_FORECAST_EU_API_TOKEN') ?: ''));

        return $token === '' ? null : new self($token);
    }

    /**
     * The forecast per UTC hour, oldest first. Several points inside one hour (a finer resolution) are averaged.
     *
     * @return list<array{ts:int, eur_mwh:float}>
     */
    public function hours(): array
    {
        $dir  = $this->cacheDir ?? sys_get_temp_dir();
        $file = $dir . '/kachow-spot-forecast-' . md5($this->zone) . '.json';
        $age  = is_file($file) ? time() - (int) filemtime($file) : PHP_INT_MAX;
        if ($age < 3600 && is_array($c = json_decode((string) file_get_contents($file), true))) {
            return $c;
        }
        try {
            $hours = $this->fetch();
        } catch (\Throwable $e) {
            if ($age < 12 * 3600 && is_array($c = json_decode((string) file_get_contents($file), true))) {
                return $c;
            }
            throw $e;
        }
        if ($hours !== []) {
            @file_put_contents($file, json_encode($hours), LOCK_EX);
        }

        return $hours;
    }

    /** @return list<array{ts:int, eur_mwh:float}> */
    private function fetch(): array
    {
        $url = self::BASE . '/forecast?' . http_build_query(['zone' => $this->zone, 'horizon' => 3, 'unit' => 'EUR/MWh']);
        [$status, $body] = ($this->transport)($url, ['Authorization: Bearer ' . $this->token, 'Accept: application/json']);
        $data = json_decode($body, true);
        if ($status !== 200 || !is_array($data)) {
            throw new RuntimeException('spotforecast.eu failed (HTTP ' . $status . ')');
        }

        return self::parse($data);
    }

    /**
     * @param array<string, mixed> $data the answer: {unit, points: [{start (UTC), value, …}]}
     *
     * @return list<array{ts:int, eur_mwh:float}>
     */
    public static function parse(array $data): array
    {
        $unit = (string) ($data['unit'] ?? 'EUR/MWh');
        $mul  = match ($unit) {
            'EUR/kWh' => 1000.0,
            'EUR/MWh' => 1.0,
            default   => null,                  // ct/kWh or anything else: not what was asked for — better no forecast than a wrong one
        };
        if ($mul === null) {
            throw new RuntimeException('spotforecast.eu answered in ' . $unit . ', expected EUR/MWh');
        }
        $by = [];
        foreach ((array) ($data['points'] ?? []) as $p) {
            if (!is_array($p) || !isset($p['start']) || !is_numeric($p['value'] ?? null)) {
                continue;
            }
            try {
                $t = new DateTimeImmutable((string) $p['start'], new DateTimeZone('UTC'));
            } catch (\Throwable) {
                continue;
            }
            $h = (int) (floor($t->getTimestamp() / 3600) * 3600);
            $by[$h][] = (float) $p['value'] * $mul;
        }
        ksort($by);
        $out = [];
        foreach ($by as $ts => $v) {
            $out[] = ['ts' => $ts, 'eur_mwh' => round(array_sum($v) / count($v), 3)];
        }

        return $out;
    }

    /** @return array{0:int,1:string} */
    private function curlGet(string $url, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_HTTPHEADER => $headers]);
        $body = curl_exec($ch);
        if ($body === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException('spotforecast.eu request failed: ' . $error);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [$status, (string) $body];
    }
}
