<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Workplaces that are the same work at different places ("DTU", "DTU Risø", "DTU Lyngby" → "DTU"). The user tells the assistant, which keeps one line per group in the
 * `work_place_groups` setting: "Group=Member, Member" (a member may also be written "Group" itself). The data layer (WorkEvents) reads the places through this, so the
 * hours card, the balances, the summaries and the exports all see ONE workplace. Pure: no database here.
 */
final class WorkPlaceGroups
{
    /** @return array<string, string> lower-case label → group name (the group's own name included) */
    public static function map(string $raw): array
    {
        $map = [];
        foreach (self::groups($raw) as $g) {
            $map[mb_strtolower($g['group'])] = $g['group'];
            foreach ($g['members'] as $m) {
                $map[mb_strtolower($m)] = $g['group'];
            }
        }

        return $map;
    }

    /** The group a label belongs to, else the label itself. @param array<string, string> $map from map() */
    public static function canon(array $map, ?string $label): ?string
    {
        if ($label === null) {
            return null;
        }
        $k = mb_strtolower(trim($label));

        return $map[$k] ?? $label;
    }

    /** @return list<array{group:string, members:list<string>}> */
    public static function groups(string $raw): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || !str_contains($line, '=')) {
                continue;
            }
            [$g, $rest] = array_map('trim', explode('=', $line, 2));
            if ($g === '') {
                continue;
            }
            $members = [];
            foreach (explode(',', $rest) as $m) {
                $m = trim($m);
                if ($m !== '' && mb_strtolower($m) !== mb_strtolower($g)) {
                    $members[] = $m;
                }
            }
            $out[] = ['group' => $g, 'members' => $members];
        }

        return $out;
    }

    /**
     * The setting text with one group added / replaced ($members = the full list of places in it) or removed (empty $members). A place can only be in one group: it is
     * taken out of any other group first.
     *
     * @param list<string> $members
     */
    public static function set(string $raw, string $group, array $members): string
    {
        $group = trim($group);
        $clean = [];
        foreach ($members as $m) {
            $m = trim((string) $m);
            if ($m !== '' && mb_strtolower($m) !== mb_strtolower($group) && !in_array(mb_strtolower($m), array_map('mb_strtolower', $clean), true)) {
                $clean[] = $m;
            }
        }
        $lines = [];
        $done  = false;
        foreach (self::groups($raw) as $g) {
            if (mb_strtolower($g['group']) === mb_strtolower($group)) {
                if ($clean !== []) {
                    $lines[] = $group . '=' . implode(', ', $clean);
                }
                $done = true;
                continue;
            }
            $keep = array_values(array_filter($g['members'], static fn (string $m): bool => !in_array(mb_strtolower($m), array_map('mb_strtolower', $clean), true)));
            if ($keep !== []) {
                $lines[] = $g['group'] . '=' . implode(', ', $keep);
            }
        }
        if (!$done && $clean !== []) {
            $lines[] = $group . '=' . implode(', ', $clean);
        }

        return implode("\n", $lines);
    }
}
