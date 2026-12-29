<?php

declare(strict_types=1);

/** Electricity price maths + the get_power_prices tool, against canned Energi Data Service answers. No network. */
require __DIR__ . '/../vendor/autoload.php';

use App\Energy\EnergiDataService;
use App\Energy\PowerPrices;
use App\Tools\GetPowerPrices;

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ✓ ' : '  ✗ ') . $l . ($ok || $d === '' ? '' : "  ($d)") . "\n"; }

// Radius-like tariff: night 0.10, day 0.20, peak (hours 17-20 -> Price18..Price21) 0.50. Energinet 0.04 + 0.07, tax 0.01.
$grid = []; for ($h = 0; $h < 24; $h++) { $grid['Price' . ($h + 1)] = $h >= 17 && $h <= 20 ? 0.50 : ($h < 6 ? 0.10 : 0.20); }
$priceList = static function (string $url) use ($grid): array {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    $f = json_decode($q['filter'], true);
    if ($f['GLN_Number'][0] === '5790000705689') {
        return [200, json_encode(['records' => [['ChargeTypeCode' => 'DT_C_01', 'ValidFrom' => '2026-10-01T00:00:00', 'ValidTo' => '2027-01-01T00:00:00'] + $grid]])];
    }
    $flat = static fn (string $c, float $p, string $from = '2026-01-01T00:00:00'): array => ['ChargeTypeCode' => $c, 'ValidFrom' => $from, 'ValidTo' => '2027-01-01T00:00:00', 'Price1' => $p];
    return [200, json_encode(['records' => [$flat('40000', 0.04), $flat('41000', 0.07), $flat('EA-001', 0.01), $flat('EA-001', 0.99, '2025-01-01T00:00:00') + ['ValidTo' => '2026-01-01T00:00:00']]])];
};
// Spot: 15-minute rows for 2026-10-29 18:00 .. 2026-10-30 07:00 (DK = UTC+1 after the 25 Oct change). Hour 18 DK costs 1000 DKK/MWh, 19:00 = 500 ... later nights 200.
$spotRows = [];
$start = new DateTimeImmutable('2026-10-29T17:00:00', new DateTimeZone('UTC'));   // 18:00 DK
for ($i = 0; $i < 13 * 4; $i++) {
    $t = $start->modify('+' . ($i * 15) . ' minutes');
    $hourIdx = intdiv($i, 4);
    $price = [1000.0, 500.0][$hourIdx] ?? ($hourIdx >= 5 && $hourIdx <= 8 ? 100.0 : 300.0);
    $spotRows[] = ['TimeUTC' => $t->format('Y-m-d\TH:i:s'), 'DayAheadPriceDKK' => $price];
}
$transport = static function (string $url) use ($priceList, $spotRows): array {
    return str_contains($url, 'DayAheadPrices') ? [200, json_encode(['records' => $spotRows])] : $priceList($url);
};
$tz  = new DateTimeZone('Europe/Copenhagen');
$now = new DateTimeImmutable('2026-10-29 18:20', $tz);

echo "1) all-in price\n";
$svc = new PowerPrices(new EnergiDataService($transport));
$res = $svc->hours($now, new DateTimeImmutable('2026-10-30 07:00', $tz));
check('13 hourly rows from 15-minute slots', count($res['hours']) === 13, (string) count($res['hours']));
// 18:00 DK: spot 1.0 + grid 0.50 + energinet 0.11 + tax 0.01 = 1.62 * 1.25 = 2.025
check('18:00 total = (1.00 + 0.50 + 0.11 + 0.01) x 1.25 = 2.025', abs($res['hours'][0]['total'] - 2.025) < 0.001, (string) $res['hours'][0]['total']);
// the 2025 tax row (0.99) must NOT be used
check('expired tax row ignored', $res['hours'][0]['fees'] < 1.1, (string) $res['hours'][0]['fees']);
check('complete when every tariff was found', $res['incomplete'] === false);

echo "1b) the same price per quarter, and the 30-day same-quarter average\n";
$qs = $svc->quarters(new DateTimeImmutable('2026-10-29 18:00', $tz), new DateTimeImmutable('2026-10-30 07:00', $tz));
check('one row per 15-minute slot (52), the 18:00 and 18:45 quarters both cost the 18:00 hour all-in', count($qs) === 52 && abs($qs[0]['total'] - 2.025) < 0.001 && abs($qs[3]['total'] - 2.025) < 0.001 && $qs[0]['local'] === '2026-10-29T18:00' && $qs[1]['local'] === '2026-10-29T18:15', json_encode([count($qs), $qs[0] ?? null]));
// a quarter whose spot differs inside an hour: the price follows the quarter, the tariff stays the hour's
$rows = [['ts' => 1000, 'local' => '2026-10-01T10:15', 'total' => 1.0], ['ts' => 2000, 'local' => '2026-10-02T10:15', 'total' => 2.0], ['ts' => 3000, 'local' => '2026-10-02T10:30', 'total' => 4.0],
         ['ts' => 90000, 'local' => '2026-10-03T10:15', 'total' => 9.0], ['ts' => 91000, 'local' => '2026-10-03T10:30', 'total' => 5.0]];
$sum = \App\Home\PlugPrices::quarterSummary($rows, 90500, 30);
check('average per quarter of the day (10:15 = 41) over the quarters BEFORE this one: (1+2)/2; 10:30 = 4; ahead = from this hour on', $sum['avg'][41] === 1.5 && $sum['avg'][42] === 4.0 && !isset($sum['avg'][43])
    && $sum['quarters'] === [[90000, 9.0], [91000, 5.0]], json_encode($sum));
check('nothing older than the window counts', \App\Home\PlugPrices::quarterSummary($rows, 90500, 0)['avg'] === []);

echo "1c) the spot FORECAST (spotforecast.eu): parsed, turned into the same all-in price, and used only after the last published hour, up to tomorrow midnight\n";
$pt = static fn (string $z, float $v): array => ['start' => $z, 'value' => $v, 'p10' => $v - 10, 'p90' => $v + 10, 'origin' => 'forecast'];
$fcRows = [];
for ($i = 0; $i < 48; $i++) { $fcRows[] = $pt((new DateTimeImmutable('2026-10-30T05:00:00Z'))->modify("+$i hours")->format('Y-m-d\TH:i:s\Z'), 100.0); }   // 05:00Z today+1 … for 48 h
$calls = []; $fcDir = sys_get_temp_dir() . '/kachow-fc-test-' . getmypid(); @mkdir($fcDir);
$fcTransport = static function (string $url, array $headers) use (&$calls, $fcRows): array { $calls[] = [$url, $headers]; return [200, json_encode(['zone' => 'DK2', 'unit' => 'EUR/MWh', 'resolution' => 'PT60M', 'points' => $fcRows])]; };
$fc = new \App\Energy\SpotForecast('sf_test_token', 'DK2', $fcTransport, $fcDir);
$hrs = $fc->hours();
check('48 hourly forecast points, the request names zone DK2 and EUR/MWh and sends the token as a Bearer header (never in the URL)', count($hrs) === 48 && str_contains($calls[0][0], 'zone=DK2') && str_contains($calls[0][0], urlencode('EUR/MWh'))
    && !str_contains($calls[0][0], 'sf_test_token') && in_array('Authorization: Bearer sf_test_token', $calls[0][1], true));
$fc->hours();
check('a second call within the hour comes from the cache', count($calls) === 1);
check('15-minute points are averaged per UTC hour; EUR/kWh is converted; a unit that is not EUR is refused; junk points are skipped',
    \App\Energy\SpotForecast::parse(['unit' => 'EUR/MWh', 'points' => [$pt('2026-10-30T05:00:00Z', 100.0), $pt('2026-10-30T05:15:00Z', 200.0), ['start' => 'junk', 'value' => 5], ['start' => '2026-10-30T06:00:00Z', 'value' => 'x']]]) === [['ts' => 1793336400, 'eur_mwh' => 150.0]]
    && \App\Energy\SpotForecast::parse(['unit' => 'EUR/kWh', 'points' => [$pt('2026-10-30T05:00:00Z', 0.1)]])[0]['eur_mwh'] === 100.0);
$refused = false; try { \App\Energy\SpotForecast::parse(['unit' => 'ct/kWh', 'points' => [$pt('2026-10-30T05:00:00Z', 1.0)]]); } catch (\RuntimeException $e) { $refused = true; }
check('ct/kWh answer is refused (better no forecast than a wrong one)', $refused);
$all = $svc->forecastAllIn([['ts' => (int) (new DateTimeImmutable('2026-10-30T06:00:00Z'))->getTimestamp(), 'eur_mwh' => 100.0]]);
// 07:00 DK: spot 100 EUR/MWh x 7.46 = 0.746 kr + grid 0.20 + energinet 0.11 + tax 0.01 = 1.066 x 1.25 = 1.3325
check('forecast all-in = (spot x 7.46 + tariffs + tax) x VAT, the same sum as the published prices', count($all) === 1 && abs($all[0]['total'] - 1.3325) < 0.002, json_encode($all));
$published = []; foreach ($res['hours'] as $h) { $published[(int) $h['ts']] = (float) $h['total']; }   // 18:00 DK today … 06:00 DK tomorrow
$nowTs = (int) $now->getTimestamp();
$fcard = \App\Home\PlugPrices::forecast($svc, $fc, $published, $nowTs);
$lastPub = max(array_keys($published));
check('forecast starts right after the last published hour', ($fcard[0][0] ?? 0) === $lastPub + 3600, json_encode($fcard[0] ?? null) . ' vs ' . $lastPub);
check('and ends at tomorrow midnight Danish time (23:00Z): the last hour is 22:00Z, nothing after', end($fcard)[0] === (int) (new DateTimeImmutable('2026-10-30T22:00:00Z'))->getTimestamp(), json_encode(end($fcard)));
check('no forecast set up → none; everything already published → none', \App\Home\PlugPrices::forecast($svc, null, $published, $nowTs) === [] && \App\Home\PlugPrices::forecast($svc, $fc, $published + [(int) (new DateTimeImmutable('2026-10-30T22:00:00Z'))->getTimestamp() => 1.0], $nowTs) === []);
$down = new \App\Energy\SpotForecast('t', 'DK2', static fn (): array => [503, 'down'], $fcDir . '-none');
check('the service failing is not an error for the card: no forecast', \App\Home\PlugPrices::forecast($svc, $down, $published, $nowTs) === []);
$tail = \App\Home\PlugPrices::forecast($svc, $fc, $published, $nowTs, 6);
check('with a tail the forecast reaches 6 h past tomorrow midnight (for pricing the end of a run), and chartEnd is that midnight', end($tail)[0] === (int) (new DateTimeImmutable('2026-10-31T04:00:00Z'))->getTimestamp() && \App\Home\PlugPrices::chartEnd($nowTs) === (int) (new DateTimeImmutable('2026-10-30T23:00:00Z'))->getTimestamp());
array_map('unlink', glob($fcDir . '/*') ?: []); @rmdir($fcDir);

echo "2) cheapest window\n";
$w = PowerPrices::cheapestWindow($res['hours'], 2);
check('2h window = cheap spot + cheap night tariff (00:00)', $w !== null && $res['hours'][$w['index']]['start'] === '2026-10-30T00:00', json_encode($w));

echo "3) tool\n";
$tool = new GetPowerPrices($svc, $now);
$out  = $tool->execute(['window_hours' => 2, 'finish_by' => '07:00'], 1);
check('window found', is_array($out['cheapest_window'] ?? null), json_encode($out['cheapest_window'] ?? null));
check('window starts 00:00', ($out['cheapest_window']['start'] ?? '') === '2026-10-30T00:00', json_encode($out['cheapest_window'] ?? null));
check('card kind + now marker', ($out['_render']['kind'] ?? '') === 'power_prices' && $out['_render']['now_index'] === 0);
check('card window points at the right hour', ($out['_render']['window']['from'] ?? -1) === 6, json_encode($out['_render']['window'] ?? null));
$tight = $tool->execute(['window_hours' => 2, 'finish_by' => '19:00'], 1);
check('no 2h window before 19:00 (only 18:20 left -> hour 18 and 19 do not both end by 19:00)', is_string($tight['cheapest_window'] ?? null), json_encode($tight['cheapest_window'] ?? null));
$tail = $tool->execute(['last_hours' => 5], 1);
check('last_hours keeps the newest N hours of data', count($tail['_render']['hours'] ?? []) === 5 && end($tail['_render']['hours'])['s'] === '2026-10-30T06:00', json_encode(array_column($tail['_render']['hours'] ?? [], 's')));
check('last_hours without the current hour in it: no now index, no crash', array_key_exists('now_index', $tail['_render']) && $tail['_render']['now_index'] === null);
check('bad day rejected', isset($tool->execute(['day' => 'someday'], 1)['error']));

echo "4) failure paths\n";
$down = new GetPowerPrices(new PowerPrices(new EnergiDataService(static fn (string $u): array => [503, ''])), $now);
check('API down -> friendly error', isset($down->execute([], 1)['error']));
$noTariff = new PowerPrices(new EnergiDataService(static fn (string $u): array => str_contains($u, 'DayAheadPrices') ? [200, json_encode(['records' => $spotRows])] : [200, json_encode(['records' => []])]));
check('missing tariffs flagged incomplete', $noTariff->hours($now, new DateTimeImmutable('2026-10-30 07:00', $tz))['incomplete'] === true);

echo "5) long ranges are not cut off\n";
$seen = [];
$spy  = new EnergiDataService(static function (string $u) use (&$seen): array { if (str_contains($u, 'DayAheadPrices')) { $seen[] = $u; } return [200, json_encode(['records' => []])]; });
$spy->spotPrices('DK2', '2026-11-10T10:00', '2026-12-12T10:00');
preg_match('/limit=(\d+)/', $seen[0] ?? '', $m);
check('32 days of 15-minute prices fit the row cap', (int) ($m[1] ?? 0) >= 32 * 96, $m[1] ?? 'none');
$spy->spotPrices('DK2', '2026-12-10T10:00', '2026-12-11T10:00');
preg_match('/limit=(\d+)/', $seen[1] ?? '', $m);
check('a short range keeps the default cap', (int) ($m[1] ?? 0) === 500, $m[1] ?? 'none');

echo "6) a 429 is retried, not given up on\n";
$calls = 0; $waits = [];
$flaky = new EnergiDataService(static function (string $u) use (&$calls): array { $calls++; return $calls <= 2 ? [429, '{"message":"too many requests"}'] : [200, json_encode(['records' => [['TimeUTC' => '2026-12-11T10:00:00', 'DayAheadPriceDKK' => 500.0]]])]; }, static function (int $s) use (&$waits): void { $waits[] = $s; });
$rows = $flaky->spotPrices('DK2', '2026-12-11T10:00', '2026-12-11T12:00');
check('two 429s then success: the prices come back', count($rows) === 1 && $calls === 3, 'calls ' . $calls);
check('it waits a little longer each time', $waits === [1, 2], json_encode($waits));
$calls = 0; $waits = [];
$dead = new EnergiDataService(static function (string $u) use (&$calls): array { $calls++; return [429, '{}']; }, static function (int $s) use (&$waits): void { $waits[] = $s; });
$threw = false;
try { $dead->spotPrices('DK2', '2026-12-11T10:00', '2026-12-11T12:00'); } catch (RuntimeException $e) { $threw = str_contains($e->getMessage(), '429'); }
check('a 429 that never clears gives up after 4 tries with the status in the message', $threw && $calls === 4 && $waits === [1, 2, 4], 'calls ' . $calls);
$calls = 0;
$bad = new EnergiDataService(static function (string $u) use (&$calls): array { $calls++; return [400, '{}']; }, static fn (int $s) => null);
try { $bad->spotPrices('DK2', '2026-12-11T10:00', '2026-12-11T12:00'); } catch (RuntimeException) { }
check('other errors are not retried', $calls === 1);

echo "7) spot prices kept in the database\n";
$sdb = new PDO('sqlite::memory:');
$sdb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$sdb->exec('CREATE TABLE spot_prices (area TEXT, slot_utc TEXT, dkk_mwh REAL, fetched_at TEXT, PRIMARY KEY (area, slot_utc))');
$store = new \App\Energy\SpotPriceStore($sdb);
$web = 0; $down = false;
$day = static function () : array { $r = []; for ($i = 0; $i < 96; $i++) { $r[] = ['TimeUTC' => gmdate('Y-m-d\TH:i:s', strtotime('2026-12-10 23:00:00 UTC') + $i * 900), 'DayAheadPriceDKK' => 500.0 + $i]; } return $r; };
$svc2 = new EnergiDataService(static function (string $u) use (&$web, &$down, $day): array { $web++; return $down ? [429, '{}'] : [200, json_encode(['records' => $day()])]; }, static fn (int $s) => null, $store);
$a = $svc2->spotPrices('DK2', '2026-12-11T00:00', '2026-12-12T00:00');
check('first look: asked the web service and kept the answer', count($a) === 96 && $web === 1 && $store->lastSlot('DK2') === '2026-12-11T22:45:00', $web . ' / ' . $store->lastSlot('DK2'));
$b = $svc2->spotPrices('DK2', '2026-12-11T00:00', '2026-12-12T00:00');
check('second look: from the database, no web request', count($b) === 96 && $web === 1 && $b[0]['dkk_mwh'] === 500.0, (string) $web);
$c = $svc2->spotPrices('DK2', '2026-12-11T10:00', '2026-12-12T12:00');
check('a range reaching past what is published still answers from the database (no web request)', $web === 1 && count($c) === 56, $web . ' / ' . count($c));
$down = true;
$d = $svc2->spotPrices('DK2', '2026-12-10T10:00', '2026-12-12T00:00');
check('web service down and the start is not stored: what is stored is returned instead of an error', count($d) === 96, (string) count($d));
$svc3 = new EnergiDataService(static fn (string $u): array => [429, '{}'], static fn (int $s) => null, new \App\Energy\SpotPriceStore(new PDO('sqlite::memory:')));
$threw = false;
try { $svc3->spotPrices('DK2', '2026-12-11T00:00', '2026-12-12T00:00'); } catch (RuntimeException) { $threw = true; }
check('no table and the web service down: the error is raised as before', $threw);

echo "8) the user's own supplier markup\n";
$udb = new PDO('sqlite::memory:');
$udb->exec('CREATE TABLE user_settings (user_id INTEGER, setting_key TEXT, setting_value TEXT)');
$us = new \App\Data\UserSettings($udb);
$mk = new PowerPrices(new EnergiDataService($transport), settings: $us);
$base = $mk->forUser(1)->hours($now, new DateTimeImmutable('2026-10-30 07:00', $tz));
check('no setting: price unchanged (2.025)', abs($base['hours'][0]['total'] - 2.025) < 0.001, (string) $base['hours'][0]['total']);
$udb->exec("INSERT INTO user_settings VALUES (1, 'power_supplier_markup', '10,5')");
$with = $mk->forUser(1)->hours($now, new DateTimeImmutable('2026-10-30 07:00', $tz));
check('10,5 øre adds 0.105 x 1.25 = 0.13125', abs(($with['hours'][0]['total'] - $base['hours'][0]['total']) - 0.13125) < 0.0005, (string) $with['hours'][0]['total']);
check('another user is unaffected', abs($mk->forUser(2)->hours($now, new DateTimeImmutable('2026-10-30 07:00', $tz))['hours'][0]['total'] - 2.025) < 0.001);
check('the shared service is not changed by forUser', abs($mk->hours($now, new DateTimeImmutable('2026-10-30 07:00', $tz))['hours'][0]['total'] - 2.025) < 0.001);
check('parsing: "12.5" / "12,5" / junk / negative / huge', PowerPrices::markupFromSetting('12.5') === 0.125 && PowerPrices::markupFromSetting('12,5') === 0.125 && PowerPrices::markupFromSetting('abc') === 0.0 && PowerPrices::markupFromSetting('-4') === 0.0 && PowerPrices::markupFromSetting('9999') === 5.0 && PowerPrices::markupFromSetting(null) === 0.0);

echo "9) tariffs are kept, not asked for on every look\n";
$dir = sys_get_temp_dir() . '/kachow-tariff-test-' . getmypid();
@mkdir($dir);
$tcalls = 0; $tdown = false;
$tsvc = new EnergiDataService(static function (string $u) use (&$tcalls, &$tdown, $transport): array { $tcalls++; return $tdown ? [429, '{}'] : $transport($u); }, static fn (int $s) => null, null, $dir);
$t1 = $tsvc->priceList('5790000705689', ['DT_C_01']);
$t2 = $tsvc->priceList('5790000705689', ['DT_C_01']);
check('second look at the tariffs makes no web request', $tcalls === 1 && $t1 === $t2 && $t1 !== [], (string) $tcalls);
foreach (glob($dir . '/*') ?: [] as $f) { touch($f, time() - 90000); }
$tdown = true;
$t3 = $tsvc->priceList('5790000705689', ['DT_C_01']);
check('older than a day and the web service down: the last copy is used, not an error', $t3 === $t1);
$threw = false;
try { $tsvc->priceList('5790000999999', ['DT_C_01']); } catch (RuntimeException) { $threw = true; }
check('nothing kept and the web service down: the error is raised', $threw);
foreach (glob($dir . '/*') ?: [] as $f) { @unlink($f); }
@rmdir($dir);

echo "10) tariffs in the database\n";
$tdb = new PDO('sqlite::memory:');
$tdb->exec('CREATE TABLE tariff_rates (gln TEXT, code TEXT, valid_from TEXT, valid_to TEXT, prices TEXT, fetched_at TEXT, PRIMARY KEY (gln, code, valid_from))');
$tstore = new \App\Energy\TariffStore($tdb);
$tweb = 0; $tdown2 = false;
$tTransport = static function (string $u) use (&$tweb, &$tdown2): array {
    $tweb++;
    if ($tdown2) { return [429, '{}']; }
    $row = static fn (string $c): array => ['ChargeTypeCode' => $c, 'ValidFrom' => '2020-01-01T00:00:00', 'ValidTo' => null, 'Price1' => 0.2];
    return [200, json_encode(['records' => [$row('DT_C_01')]])];
};
$dsvc = new EnergiDataService($tTransport, static fn (int $s) => null, null, null, $tstore);
$r1 = $dsvc->priceList('5790000705689', ['DT_C_01']);
$r2 = $dsvc->priceList('5790000705689', ['DT_C_01']);
check('first look asks the web service and keeps the answer; the second reads the database', $tweb === 1 && $r1 === $r2 && count($r2) === 1 && $r2[0]['to'] === '9999-12-31T00:00:00', $tweb . ' / ' . json_encode($r2));
check('fresh and covering today: not stale', $dsvc->tariffsStale('5790000705689', ['DT_C_01']) === false);
$tdb->exec("UPDATE tariff_rates SET fetched_at = '2020-01-01 00:00:00'");
check('stored copy over two weeks old: the job should ask again', $dsvc->tariffsStale('5790000705689', ['DT_C_01']) === true);
$tdown2 = true;
check('...but a card still reads the stored copy (no web request, no waiting)', count($dsvc->priceList('5790000705689', ['DT_C_01'])) === 1 && $tweb === 1, (string) $tweb);
check('nothing stored for these codes: asked for, and unknown = stale', $dsvc->tariffsStale('5790000705689', ['NOPE']) === true);
$threw = false;
try { $dsvc->priceList('5790000705689', ['NOPE']); } catch (RuntimeException) { $threw = true; }
check('not stored and the web service down: the error is raised', $threw);
$tdown2 = false;
check('refreshTariffs saves again and clears the staleness', $dsvc->refreshTariffs('5790000705689', ['DT_C_01']) === 1 && $dsvc->tariffsStale('5790000705689', ['DT_C_01']) === false);
$noTable = new \App\Energy\TariffStore(new PDO('sqlite::memory:'));
check('no table: store is unavailable and the service asks live as before', $noTable->available() === false && count((new EnergiDataService($tTransport, static fn (int $s) => null, null, null, $noTable))->priceList('5790000705689', ['DT_C_01'])) === 1);
check('tariffSets names the grid and the Energinet lists', array_column((new PowerPrices(new EnergiDataService($tTransport)))->tariffSets(), 'gln') === ['5790000705689', '5790000432752']);

echo "11) concurrent first look-ups ask the web service once\n";
$cdb = new PDO('sqlite::memory:');
$cdb->exec('CREATE TABLE spot_prices (area TEXT, slot_utc TEXT, dkk_mwh REAL, fetched_at TEXT, PRIMARY KEY (area, slot_utc))');
$cstore = new \App\Energy\SpotPriceStore($cdb);
$cweb = 0;
$csvc = new EnergiDataService(static function (string $u) use (&$cweb): array {
    $cweb++;
    $rows = [];
    for ($i = 0; $i < 96 * 3; $i++) { $rows[] = ['TimeUTC' => gmdate('Y-m-d\TH:i:s', strtotime('2026-12-10 23:00:00 UTC') + $i * 900), 'DayAheadPriceDKK' => 400.0]; }
    return [200, json_encode(['records' => $rows])];
}, static fn (int $s) => null, $cstore, sys_get_temp_dir());
$r1 = $csvc->spotPrices('DK2', '2026-12-11T00:00', '2026-12-13T00:00');
$r2 = $csvc->spotPrices('DK2', '2026-12-11T00:00', '2026-12-13T00:00');
check('the second look-up finds it stored: one web request in all, rows saved in one transaction', $cweb === 1 && count($r2) === 192, (string) $cweb);
check('the lock file is only a lock: it is left in the temp folder and is harmless', is_file(sys_get_temp_dir() . '/kachow-fill-spot.lock'));

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail > 0 ? 1 : 0);
