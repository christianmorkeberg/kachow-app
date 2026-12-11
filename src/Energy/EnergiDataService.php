<?php

declare(strict_types=1);

namespace App\Energy;

use RuntimeException;

/**
 * Thin client for Energi Data Service (Energinet's open API, api.energidataservice.dk) — no key needed.
 * Two datasets: DayAheadPrices (spot price per price area, 15-minute steps since 2025-10-01) and
 * DatahubPricelist (grid / Energinet tariffs and the electricity tax, with validity periods).
 */
final class EnergiDataService
{
    private const BASE = 'https://api.energidataservice.dk/dataset/';

    /** @var callable(string):array{0:int,1:string} */
    private $transport;
    /** @var callable(int):void */
    private $sleep;

    /** How long the tariff lists are reused (they change a few times a year, so a day is safe); a failing web service falls back to the last copy however old. */
    private const TARIFF_TTL = 86400;

    /** The stored tariffs are asked for again by the background job when the copy is older than this (a fetch already includes the periods announced ahead). */
    public const TARIFF_REFRESH_DAYS = 14;

    public function __construct(?callable $transport = null, ?callable $sleep = null, private ?SpotPriceStore $store = null, private ?string $cacheDir = null, private ?TariffStore $tariffs = null)
    {
        $this->transport = $transport ?? [$this, 'curlGet'];
        $this->sleep     = $sleep ?? static function (int $s): void { sleep($s); };
    }

    /**
     * Spot price rows in [startDk, endDk) — both Danish local "Y-m-d\TH:i", end exclusive. Oldest first.
     *
     * @return list<array{utc:string, dkk_mwh:float}> utc = "Y-m-d\TH:i:s" in UTC
     */
    public function spotPrices(string $area, string $startDk, string $endDk): array
    {
        // The prices are published once a day, so they are kept in the database (filled by the background job): read them from there; ask the web service only when the
        // start of the range is not stored yet (a fresh install, or a long look back), and keep what it answers. A tail that is not published yet is simply absent.
        if ($this->store !== null && $this->store->available()) {
            $tz      = new \DateTimeZone('Europe/Copenhagen');
            $utc     = new \DateTimeZone('UTC');
            $fromUtc = (new \DateTimeImmutable($startDk, $tz))->setTimezone($utc);
            $toUtc   = (new \DateTimeImmutable($endDk, $tz))->setTimezone($utc);
            $read    = function () use ($area, $fromUtc, $toUtc): array {
                $have = $this->store->range($area, $fromUtc->format('Y-m-d\TH:i:s'), $toUtc->format('Y-m-d\TH:i:s'));

                return [$have, $have !== [] && (int) strtotime($have[0]['utc'] . ' UTC') <= $fromUtc->getTimestamp() + 3600];
            };
            [$have, $headOk] = $read();
            if ($headOk) {
                return $have;
            }

            // One request at a time asks the web service: a card fires several requests at once, and each would ask for the same thing (and be told 429). The others wait, then find it stored.
            return $this->single('spot', function () use ($read, $area, $startDk, $endDk): array {
                [$have, $headOk] = $read();
                if ($headOk) {
                    return $have;
                }
                try {
                    $rows = $this->fetchSpot($area, $startDk, $endDk);
                } catch (\Throwable $e) {
                    if ($have !== []) {
                        return $have;   // the web service is not answering: what is stored is better than nothing
                    }
                    throw $e;
                }
                $this->store->save($area, $rows);

                return $rows;
            });
        }

        return $this->fetchSpot($area, $startDk, $endDk);
    }

    /**
     * The same rows straight from the web service (with the 429 retry).
     *
     * @return list<array{utc:string, dkk_mwh:float}>
     */
    public function fetchSpot(string $area, string $startDk, string $endDk): array
    {
        // 4 slots an hour (15-minute prices); the row cap must cover the whole range, or a long one (the appliance cards look 30 days back) is cut off long before today.
        $secs  = max(0, (int) strtotime($endDk . ' UTC') - (int) strtotime($startDk . ' UTC'));
        $limit = max(500, (int) ceil($secs / 900) + 100);
        $data = $this->getJson('DayAheadPrices', [
            'start'   => $startDk,
            'end'     => $endDk,
            'filter'  => json_encode(['PriceArea' => [$area]], JSON_THROW_ON_ERROR),
            'sort'    => 'TimeUTC asc',
            'columns' => 'TimeUTC,DayAheadPriceDKK',
            'limit'   => (string) $limit,
        ]);
        $rows = [];
        foreach ($data['records'] ?? [] as $r) {
            if (is_array($r) && isset($r['TimeUTC'], $r['DayAheadPriceDKK']) && is_numeric($r['DayAheadPriceDKK'])) {
                $rows[] = ['utc' => (string) $r['TimeUTC'], 'dkk_mwh' => (float) $r['DayAheadPriceDKK']];
            }
        }

        return $rows;
    }

    /**
     * Price-list rows (tariffs / taxes) for one charge owner and a set of charge-type codes. Prices are DKK per kWh
     * (Price1..Price24 = hour of day, Danish local time) excluding VAT.
     *
     * @param list<string> $codes
     *
     * @return list<array{code:string, from:string, to:string, prices:list<float>}> from/to = Danish local "Y-m-d\TH:i:s"
     */
    public function priceList(string $gln, array $codes): array
    {
        // The database first: the tariffs hardly ever change, so they are asked for only when nothing stored covers today (a fresh install); the background job keeps them current.
        if ($this->tariffs !== null && $this->tariffs->available()) {
            $have = $this->tariffs->rows($gln, $codes);
            if (self::covers($have, $codes)) {
                return $have;
            }

            return $this->single('tariffs', function () use ($gln, $codes, $have): array {
                $now = $this->tariffs->rows($gln, $codes);   // another request may have stored them while this one waited
                if (self::covers($now, $codes)) {
                    return $now;
                }
                try {
                    $rows = $this->fetchPriceList($gln, $codes);
                } catch (\Throwable $e) {
                    if ($have !== []) {
                        return $have;   // the web service is not answering: what is stored is better than nothing
                    }
                    throw $e;
                }
                $this->tariffs->save($gln, $rows);

                return $rows;
            });
        }
        // Without the table: tariffs hardly ever change, yet every card refresh asked for them live (and a throttled answer meant seconds of waiting): keep them in a file for a day.
        $file = $this->cacheDir === null ? null : rtrim($this->cacheDir, '/') . '/kachow-tariffs-' . md5($gln . '|' . implode(',', $codes)) . '.json';
        if ($file !== null && is_file($file) && time() - (int) filemtime($file) < self::TARIFF_TTL) {
            $cached = json_decode((string) @file_get_contents($file), true);
            if (is_array($cached) && $cached !== []) {
                return $cached;
            }
        }
        try {
            $rows = $this->fetchPriceList($gln, $codes);
        } catch (\Throwable $e) {
            $old = $file !== null && is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
            if (is_array($old) && $old !== []) {
                return $old;    // the web service is not answering: the last copy of the tariffs is better than none
            }
            throw $e;
        }
        if ($file !== null && $rows !== []) {
            @file_put_contents($file, json_encode($rows), LOCK_EX);
        }

        return $rows;
    }

    /** Runs $fn while holding a lock shared by every request of this server (a file in the temp folder), so only one at a time goes to the web service; gives up waiting after 25 s. */
    private function single(string $name, callable $fn): mixed
    {
        $h = @fopen(rtrim($this->cacheDir ?? sys_get_temp_dir(), '/') . '/kachow-fill-' . $name . '.lock', 'c');
        if ($h === false) {
            return $fn();
        }
        try {
            for ($i = 0; $i < 125 && !flock($h, LOCK_EX | LOCK_NB); $i++) {
                usleep(200000);
            }

            return $fn();
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /** True when the stored tariffs are missing a rate for today or were fetched over TARIFF_REFRESH_DAYS ago: time for the background job to ask again. @param list<string> $codes */
    public function tariffsStale(string $gln, array $codes): bool
    {
        if ($this->tariffs === null || !$this->tariffs->available()) {
            return false;
        }
        $at = $this->tariffs->oldestFetch($gln, $codes);

        return $at === null || time() - $at > self::TARIFF_REFRESH_DAYS * 86400 || !self::covers($this->tariffs->rows($gln, $codes), $codes);
    }

    /** Asks the web service for the tariffs and keeps them. @param list<string> $codes @return int rows saved */
    public function refreshTariffs(string $gln, array $codes): int
    {
        $rows = $this->fetchPriceList($gln, $codes);

        return $this->tariffs === null ? 0 : $this->tariffs->save($gln, $rows);
    }

    /** Whether every code has a rate valid right now (Danish local time). @param list<array{code:string, from:string, to:string, prices:list<float>}> $rows @param list<string> $codes */
    private static function covers(array $rows, array $codes): bool
    {
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Copenhagen')))->format('Y-m-d\TH:i:s');
        foreach ($codes as $code) {
            $ok = false;
            foreach ($rows as $r) {
                if ($r['code'] === $code && $r['from'] <= $now && $now < $r['to']) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $codes
     *
     * @return list<array{code:string, from:string, to:string, prices:list<float>}>
     */
    private function fetchPriceList(string $gln, array $codes): array
    {
        $data = $this->getJson('DatahubPricelist', [
            'filter' => json_encode(['GLN_Number' => [$gln], 'ChargeTypeCode' => $codes], JSON_THROW_ON_ERROR),
            'sort'   => 'ValidFrom desc',
            'limit'  => '60',
        ]);
        $rows = [];
        foreach ($data['records'] ?? [] as $r) {
            if (!is_array($r) || !isset($r['ChargeTypeCode'], $r['ValidFrom'])) {
                continue;
            }
            $prices = [];
            for ($h = 1; $h <= 24; $h++) {
                $prices[] = isset($r['Price' . $h]) && is_numeric($r['Price' . $h]) ? (float) $r['Price' . $h] : 0.0;
            }
            $rows[] = [
                'code'   => (string) $r['ChargeTypeCode'],
                'from'   => (string) $r['ValidFrom'],
                'to'     => (string) ($r['ValidTo'] ?? '9999-12-31T00:00:00'),
                'prices' => $prices,
            ];
        }

        return $rows;
    }

    /** @param array<string, string> $query @return array<string, mixed> */
    private function getJson(string $dataset, array $query): array
    {
        $url = self::BASE . $dataset . '?' . http_build_query($query);
        [$status, $body] = \App\Support\RetryHttp::run(fn (): array => ($this->transport)($url), [429, 502, 503, 504], $this->sleep);
        $data = json_decode($body, true);
        if ($status !== 200 || !is_array($data)) {
            throw new RuntimeException('Energi Data Service ' . $dataset . ' failed (HTTP ' . $status . ')');
        }

        return $data;
    }

    /** @return array{0:int,1:string} */
    private function curlGet(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        if ($body === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException('Energi Data Service request failed: ' . $error);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [$status, (string) $body];
    }
}
