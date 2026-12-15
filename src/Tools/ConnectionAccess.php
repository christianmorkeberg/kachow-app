<?php

declare(strict_types=1);

namespace App\Tools;

use App\Data\Connections;

/**
 * Single, auditable gate for cross-user reads. Given the acting (viewing) user
 * and a named person, it confirms an ACCEPTED connection exists and that the
 * person shares the requested app — returning the owner's id only then.
 *
 * Keeping this in one place means the "controlled hole" in per-user scoping has
 * exactly one implementation to review.
 */
final class ConnectionAccess
{
    /**
     * @param string|list<string> $app The app (scope) that must be shared; with a list, any one of them is enough.
     * @param string|null $denyMessage Custom error when the scope isn't granted
     *                                  (e.g. for a write grant, where "they don't
     *                                  share their workouts_log with you" reads badly).
     * @return array{owner_id: int, person: array<string, mixed>}|array{error: string}
     */
    public static function resolve(
        Connections $connections,
        int $viewerId,
        string $person,
        string|array $app,
        ?string $denyMessage = null
    ): array {
        $person = trim($person);
        if ($person === '') {
            return ['error' => 'Specify who (email or name).'];
        }

        $entry = $connections->resolveByOther($viewerId, $person);
        if ($entry === null) {
            // Name the user's connections, so the model can retry with the right one instead of guessing again or calling list_connections first.
            $names = array_values(array_filter(array_map(
                static fn (array $e): string => (string) (($e['person']['name'] ?? '') ?: ($e['person']['email'] ?? '')),
                array_filter($connections->listForUser($viewerId), static fn (array $e): bool => ($e['status'] ?? '') === 'accepted')
            )));

            return ['error' => 'You are not connected with "' . $person . '". '
                . ($names === [] ? 'The user has no connections yet.' : 'The user\'s connections: ' . implode(', ', $names) . '.')];
        }
        if ($entry['status'] !== 'accepted') {
            return ['error' => 'Your connection with them is not active yet.'];
        }

        $ownerId = (int) $entry['person']['id'];
        $apps = (array) $app;
        if (array_intersect($apps, $connections->sharedScopes($ownerId, $viewerId)) === []) {
            return ['error' => $denyMessage ?? ('They do not share their ' . $apps[0] . ' with you.')];
        }

        return ['owner_id' => $ownerId, 'person' => $entry['person']];
    }

    /**
     * Marks a card as showing ANOTHER person's data: the page titles it with their name and must not
     * offer controls or refreshes that would act on (or fetch) the viewer's own data instead.
     *
     * @param array<string, mixed> $card
     * @param array<string, mixed> $person
     * @return array<string, mixed>
     */
    public static function attribute(array $card, array $person): array
    {
        $card['person']   = ['name' => (string) ($person['name'] ?? ''), 'email' => (string) ($person['email'] ?? '')];
        $card['readonly'] = true;

        return $card;
    }
}
