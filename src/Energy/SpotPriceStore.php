<?php

declare(strict_types=1);

namespace App\Energy;

use App\Database;
use PDO;
use Throwable;

/**
 * The day-ahead spot prices kept in the database (table spot_prices), so the cards do not ask Energinet's web service on every open. Filled by bin/spot-prices-cron.php
 * and by any live fetch that had to happen. Never throws: without the table (migration not run) or the database it is simply "not available" and the callers ask live.
 */
final class SpotPriceStore
{
    private ?bool $ok = null;

    public function __construct(private ?PDO $db = null)
    {
    }

    public function available(): bool
    {
        if ($this->ok === null) {
            try {
                $this->db ??= Database::get();
                $this->db->query('SELECT 1 FROM spot_prices LIMIT 1');
                $this->ok = true;
            } catch (Throwable) {
                $this->ok = false;
            }
        }

        return $this->ok;
    }

    /**
     * Slots with start in [fromUtc, toUtc), oldest first. Times are UTC "Y-m-d\TH:i:s".
     *
     * @return list<array{utc:string, dkk_mwh:float}>
     */
    public function range(string $area, string $fromUtc, string $toUtc): array
    {
        if (!$this->available()) {
            return [];
        }
        try {
            $st = $this->db->prepare('SELECT slot_utc, dkk_mwh FROM spot_prices WHERE area = :a AND slot_utc >= :f AND slot_utc < :t ORDER BY slot_utc');
            $st->execute([':a' => $area, ':f' => str_replace('T', ' ', $fromUtc), ':t' => str_replace('T', ' ', $toUtc)]);

            return array_map(static fn (array $r): array => ['utc' => str_replace(' ', 'T', (string) $r['slot_utc']), 'dkk_mwh' => (float) $r['dkk_mwh']], $st->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable) {
            return [];
        }
    }

    /** The start of the latest stored slot ("Y-m-d\TH:i:s" UTC), or null. */
    public function lastSlot(string $area): ?string
    {
        if (!$this->available()) {
            return null;
        }
        try {
            $st = $this->db->prepare('SELECT MAX(slot_utc) FROM spot_prices WHERE area = :a');
            $st->execute([':a' => $area]);
            $v = $st->fetchColumn();

            return $v ? str_replace(' ', 'T', (string) $v) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param list<array{utc:string, dkk_mwh:float}> $rows @return int rows saved */
    public function save(string $area, array $rows): int
    {
        if (!$this->available() || $rows === []) {
            return 0;
        }
        try {
            $st  = $this->db->prepare('REPLACE INTO spot_prices (area, slot_utc, dkk_mwh, fetched_at) VALUES (:a, :s, :p, :n)');
            $now = gmdate('Y-m-d H:i:s');
            $n   = 0;
            $tx  = !$this->db->inTransaction() && $this->db->beginTransaction();   // one commit for ~3000 rows (a 30-day fill) instead of one per row
            try {
                foreach ($rows as $r) {
                    $st->execute([':a' => $area, ':s' => str_replace('T', ' ', (string) $r['utc']), ':p' => (float) $r['dkk_mwh'], ':n' => $now]);
                    $n++;
                }
                if ($tx) {
                    $this->db->commit();
                }
            } catch (Throwable $e) {
                if ($tx && $this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                throw $e;
            }

            return $n;
        } catch (Throwable) {
            return 0;
        }
    }
}
