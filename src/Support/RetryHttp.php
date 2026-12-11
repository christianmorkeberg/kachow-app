<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Asks again when a service says "too many requests" (429) or is briefly unavailable (502–504): waits a little longer each time and only then gives up and lets the
 * caller see the status. One place for the rule "on a 429 you must retry", used by every outside call that does not have its own loop.
 */
final class RetryHttp
{
    /** Seconds to wait before each retry (so at most 4 tries). */
    public const WAITS = [1, 2, 4];

    /**
     * @param callable():array{0:int,1:string} $call returns [status, body]
     * @param list<int> $statuses the statuses worth another try
     * @param (callable(int):void)|null $sleep injectable for tests
     *
     * @return array{0:int,1:string}
     */
    public static function run(callable $call, array $statuses = [429, 502, 503, 504], ?callable $sleep = null): array
    {
        $sleep ??= static function (int $s): void { sleep($s); };
        [$status, $body] = $call();
        foreach (self::WAITS as $wait) {
            if (!in_array($status, $statuses, true)) {
                break;
            }
            $sleep($wait);
            [$status, $body] = $call();
        }

        return [$status, $body];
    }
}
