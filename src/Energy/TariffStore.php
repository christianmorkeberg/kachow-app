<?php

declare(strict_types=1);

namespace App\Energy;

use App\Database;
use PDO;
use Throwable;

/**
 * The tariffs and the electricity tax kept in the database (table tariff_rates): they hardly ever change, so the cards read them from here and the web service is asked
 * only when no stored rate covers today or the copy is old. Never throws: without the table (migration not run) it is simply "not available".
 */
final class TariffStore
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
                $this->db->query('SELECT 1 FROM tariff_rates LIMIT 1');
                $this->ok = true;
            } catch (Throwable) {
                $this->ok = false;
            }
        }

        return $this->ok;
    }

    /**
     * The stored rows of a charge owner for the given codes, newest period first.
     *
     * @param list<string> $codes
     *
     * @return list<array{code:string, from:string, to:string, prices:list<float>}>
     */
    public function rows(string $gln, array $codes): array
    {
        if (!$this->available() || $codes === []) {
            return [];
        }
        try {
            $in = implode(',', array_fill(0, count($codes), '?'));
            $st = $this->db->prepare('SELECT code, valid_from, valid_to, prices FROM tariff_rates WHERE gln = ? AND code IN (' . $in . ') ORDER BY valid_from DESC');
            $st->execute([$gln, ...array_values($codes)]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $prices = json_decode((string) $r['prices'], true);
                if (!is_array($prices)) {
                    continue;
                }
                $out[] = [
                    'code'   => (string) $r['code'],
                    'from'   => str_replace(' ', 'T', (string) $r['valid_from']),
                    'to'     => str_replace(' ', 'T', (string) $r['valid_to']),
                    'prices' => array_map('floatval', array_values($prices)),
                ];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * When the oldest of these rows was fetched (unix time), or null when there are none.
     *
     * @param list<string> $codes
     */
    public function oldestFetch(string $gln, array $codes): ?int
    {
        if (!$this->available() || $codes === []) {
            return null;
        }
        try {
            $in = implode(',', array_fill(0, count($codes), '?'));
            $st = $this->db->prepare('SELECT MIN(fetched_at) FROM tariff_rates WHERE gln = ? AND code IN (' . $in . ')');
            $st->execute([$gln, ...array_values($codes)]);
            $v = $st->fetchColumn();

            return $v ? (int) strtotime((string) $v . ' UTC') : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param list<array{code:string, from:string, to:string, prices:list<float>}> $rows @return int rows saved */
    public function save(string $gln, array $rows): int
    {
        if (!$this->available() || $rows === []) {
            return 0;
        }
        try {
            $st  = $this->db->prepare('REPLACE INTO tariff_rates (gln, code, valid_from, valid_to, prices, fetched_at) VALUES (:g, :c, :f, :t, :p, :n)');
            $now = gmdate('Y-m-d H:i:s');
            $n   = 0;
            foreach ($rows as $r) {
                $st->execute([':g' => $gln, ':c' => $r['code'], ':f' => str_replace('T', ' ', $r['from']), ':t' => str_replace('T', ' ', $r['to']), ':p' => json_encode($r['prices']), ':n' => $now]);
                $n++;
            }

            return $n;
        } catch (Throwable) {
            return 0;
        }
    }
}
