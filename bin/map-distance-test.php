<?php

declare(strict_types=1);

/** MapDistance against canned answers: the requests go to HeiGIT's host (api.openrouteservice.org was removed 2026-11-24 and answers 410), the key is sent, the distance is parsed. */
require __DIR__ . '/../vendor/autoload.php';

use App\Maps\MapDistance;

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ✓ ' : '  ✗ ') . $l . ($ok || $d === '' ? '' : "  ($d)") . "\n"; }

$urls = [];
$transport = static function (string $url) use (&$urls): array {
    $urls[] = $url;
    if (str_contains($url, '/pelias/')) {
        return [200, json_encode(['features' => [['geometry' => ['coordinates' => [12.5, 55.7]], 'properties' => ['label' => 'Somewhere 1']]]])];
    }

    return [200, json_encode(['features' => [['properties' => ['summary' => ['distance' => 12345.0]]]]])];
};
$md  = new MapDistance('test-key', $transport);
$res = $md->lookup('Home 1', 'Work 2');
check('12.3 km one way, 24.6 round trip', $res['one_way_km'] === 12.3 && $res['round_trip_km'] === 24.6, json_encode($res));
check('geocoding goes to api.heigit.org/pelias/v1/search, directions to api.heigit.org/openrouteservice/v2/directions/driving-car',
    str_starts_with($urls[0], 'https://api.heigit.org/pelias/v1/search?') && str_starts_with(end($urls), 'https://api.heigit.org/openrouteservice/v2/directions/driving-car?'), json_encode($urls));
check('the old host is gone from every request, the key is sent', !array_filter($urls, static fn (string $u): bool => str_contains($u, 'api.openrouteservice.org')) && str_contains($urls[0], 'api_key=test-key'));
$gone = new MapDistance('k', static fn (string $u): array => [410, ''], 1);
$msg = ''; try { $gone->lookup('A', 'B'); } catch (\RuntimeException $e) { $msg = $e->getMessage(); }
check('a 410 is an error the tool reports (and the assistant then asks for the km)', str_contains($msg, '410'), $msg);

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail > 0 ? 1 : 0);
