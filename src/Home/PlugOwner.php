<?php

declare(strict_types=1);

namespace App\Home;

use App\Data\Connections;

/**
 * Whose smart plugs a user looks at. The plugs of a household report into ONE account (the person who put the script on them); the others in the home use them through
 * the same "home" sharing a connected person already grants for lights and thermostats (HomeOwner), so there is no extra switch to find.
 *
 * A user whose own plugs have reported always sees their own. Otherwise the first accepted connection that shares "home" AND has plugs that reported wins. With neither, the user
 * is their own owner and the usual "no plug has reported yet" answer applies. The plugs belong to the home, not to a person: everyone in it reads, names and switches the same plugs (the account they report into is only where the data is kept).
 */
final class PlugOwner
{
    public const SCOPE = 'home';

    public function __construct(private ?Connections $connections = null, private ?PlugPower $plugs = null)
    {
    }

    /**
     * @return array{owner_id: int, shared: bool, name: ?string} shared = the plugs belong to someone else
     */
    public function resolve(int $userId): array
    {
        try {
            $plugs = $this->plugs ??= new PlugPower();
            if ($plugs->plugs($userId) !== []) {
                return ['owner_id' => $userId, 'shared' => false, 'name' => null];
            }
            foreach (($this->connections ??= new Connections())->listForUser($userId) as $c) {
                if (($c['status'] ?? '') !== 'accepted' || !in_array(self::SCOPE, $c['they_share'] ?? [], true)) {
                    continue;
                }
                $ownerId = (int) $c['person']['id'];
                if ($plugs->plugs($ownerId) !== []) {
                    return ['owner_id' => $ownerId, 'shared' => true, 'name' => (string) ($c['person']['name'] ?? '') ?: null];
                }
            }
        } catch (\Throwable) {
            // no database / tables: the user is their own owner
        }

        return ['owner_id' => $userId, 'shared' => false, 'name' => null];
    }
}
