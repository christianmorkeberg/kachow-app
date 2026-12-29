<?php

declare(strict_types=1);

namespace App\Assistant;

/**
 * Which tools a turn would send if the tool list were TARGETED instead of complete (today every call sends all ~190 declarations, ~200,000 characters).
 * Pure: the shadow (Diagnostics\ToolShadow) feeds it the user's tool history and the current list, and checks afterwards whether the tools the model really called
 * would have been there — before anything is switched.
 *
 * The would-be set is the union of:
 *   - MATCHED: the tools of the areas the message (and the turns just before it) is about — relevance, so a rare "export my data" still finds export;
 *   - TOP N:   the user's most used tools, recent use weighing more (half-life HALF_LIFE_DAYS over WINDOW_DAYS) — the everyday set, also for chaining across areas;
 *   - NEW:     a tool first seen less than GRACE_DAYS ago — a fair chance before it has any history;
 *   - CORE:    a handful that must always be there (remembering facts, the dev-idea offer, running a routine by its phrase, "what can you do").
 * The size of the top set is not fixed yet: the shadow logs each called tool's RANK, so the miss rate for any N can be read afterwards (SIZES are the ones shown).
 */
final class ToolRanker
{
    public const HALF_LIFE_DAYS = 14;
    public const WINDOW_DAYS    = 60;
    public const GRACE_DAYS     = 21;
    public const SIZES          = [10, 20, 30, 40];
    /** The shadow's misses at top 30 were all generic tools asked for without a keyword the router knows — settings, export, code, location history, mail — so they are always there. */
    public const CORE           = ['remember_about_me', 'note_dev_idea', 'run_routine', 'explain_capabilities', 'get_settings', 'update_setting', 'export_data', 'run_python',
        'get_stays', 'get_location_day', 'get_trips', 'get_emails', 'read_email'];
    /** How many of the user's most used tools a targeted list holds (the shadow: 6 % of turns missed one, at 60 % less text per call). */
    public const TARGET_N       = 30;
    /** The escape hatch of a targeted list: unlocks every tool for the rest of the turn. Not a registry tool — the loop answers it itself. */
    public const MORE_TOOLS     = 'more_tools';

    /** Always carried with their full declaration, whatever the usage: small and generic enough that an extra round to load them would be silly or they must be at hand. */
    public const FULL_ALWAYS    = ['remember_about_me', 'run_routine', 'explain_capabilities', 'get_settings'];
    /** A declaration shorter than this is not worth an index line and an extra round to load: it stays in full. */
    public const INDEX_MIN      = 1000;
    /** Longest index line, in chars. */
    public const INDEX_LINE     = 100;

    /** Never judged here: the web tools are opt-in per turn, by their own consent rule. */
    public const IGNORED = ['web_search', 'fetch_webpage', 'more_tools'];

    /**
     * A score per tool from its calls: each call counts 0.5^(age in days / half-life), calls older than the window not at all. Highest first.
     *
     * @param list<array{tool:string, at:int}> $calls unix seconds
     * @return array<string, float>
     */
    public static function scores(array $calls, int $now): array
    {
        $out = [];
        foreach ($calls as $c) {
            $age = max(0, $now - (int) $c['at']) / 86400;
            if ($age > self::WINDOW_DAYS) {
                continue;
            }
            $out[$c['tool']] = ($out[$c['tool']] ?? 0.0) + 0.5 ** ($age / self::HALF_LIFE_DAYS);
        }
        arsort($out);

        return $out;
    }

    /** @param array<string, float> $scores @return array<string, int> tool → rank (1 = most used) */
    public static function ranks(array $scores): array
    {
        $r = [];
        $i = 0;
        foreach (array_keys($scores) as $tool) {
            $r[$tool] = ++$i;
        }

        return $r;
    }

    /**
     * The would-be sets for this turn, and how big each would be.
     *
     * @param array<string, int> $sizes     every current tool → its declaration size in chars
     * @param list<string>       $matched   tools of the matched areas
     * @param array<string, int> $ranks     tool → rank
     * @param array<string, int> $firstSeen tool → unix seconds it was first seen
     * @return array{matched: list<string>, new: list<string>, core: list<string>, total: int, sizes: array<int, int>}
     */
    public static function plan(array $sizes, array $matched, array $ranks, array $firstSeen, int $now): array
    {
        $exists  = static fn (array $names): array => array_values(array_filter(array_unique($names), static fn (string $n): bool => isset($sizes[$n])));
        $matched = $exists($matched);
        $core    = $exists(self::CORE);
        $new     = $exists(array_keys(array_filter($firstSeen, static fn (int $at): bool => $now - $at < self::GRACE_DAYS * 86400)));
        $base    = array_fill_keys(array_merge($matched, $core, $new), true);
        $bySize  = [];
        foreach (self::SIZES as $n) {
            $set = $base;
            foreach ($ranks as $tool => $rank) {
                if ($rank <= $n && isset($sizes[$tool])) {
                    $set[$tool] = true;
                }
            }
            $bySize[$n] = array_sum(array_map(static fn (string $t): int => $sizes[$t], array_keys($set)));
        }

        return ['matched' => $matched, 'new' => $new, 'core' => $core, 'total' => array_sum($sizes), 'sizes' => $bySize];
    }

    /**
     * What fills a targeted list of top N, in chars, each tool counted once in the first part it belongs to: core, then matched areas, then new, then the
     * user's top N; plus every matched area with the size of its own tools (areas overlap, so those do not add up). For Insights: which part to trim.
     *
     * @param array{matched: list<string>, new: list<string>, core: list<string>} $plan
     * @param array<string, int>    $ranks
     * @param array<string, int>    $sizes      tool → chars
     * @param array<string, list<string>> $groupTools matched area → its tools
     * @return array{core:int, matched:int, new:int, top:int, total:int, groups: array<string, int>}
     */
    public static function parts(array $plan, array $ranks, array $sizes, array $groupTools, int $n = self::TARGET_N): array
    {
        $seen  = [];
        $chars = static function (array $names) use (&$seen, $sizes): int {
            $sum = 0;
            foreach ($names as $t) {
                if (!isset($seen[$t]) && isset($sizes[$t])) {
                    $seen[$t] = true;
                    $sum += $sizes[$t];
                }
            }

            return $sum;
        };
        $out = ['core' => $chars($plan['core']), 'matched' => $chars($plan['matched']), 'new' => $chars($plan['new']),
            'top' => $chars(array_keys(array_filter($ranks, static fn (int $r): bool => $r <= $n)))];
        $out['total']  = $out['core'] + $out['matched'] + $out['new'] + $out['top'];
        $out['groups'] = [];
        foreach ($groupTools as $g => $tools) {
            $out['groups'][$g] = array_sum(array_map(static fn (string $t): int => $sizes[$t] ?? 0, $tools));
        }

        return $out;
    }

    /**
     * For each tool the model really called: would it have been there, and why (matched / core / new / its rank)?
     *
     * @param array{matched: list<string>, new: list<string>, core: list<string>} $plan
     * @param array<string, int> $ranks
     * @param list<string>       $called
     * @return list<array{tool:string, rank:?int, matched:bool, core:bool, new:bool}>
     */
    public static function evaluate(array $plan, array $ranks, array $called): array
    {
        $out = [];
        foreach (array_values(array_unique($called)) as $tool) {
            if (in_array($tool, self::IGNORED, true)) {
                continue;
            }
            $out[] = [
                'tool'    => $tool,
                'rank'    => $ranks[$tool] ?? null,
                'matched' => in_array($tool, $plan['matched'], true),
                'core'    => in_array($tool, $plan['core'], true),
                'new'     => in_array($tool, $plan['new'], true),
            ];
        }

        return $out;
    }

    /**
     * The tool names a TARGETED turn sends: matched areas + core + new + the user's top N by rank (only tools that exist).
     *
     * @param array{matched: list<string>, new: list<string>, core: list<string>} $plan
     * @param array<string, int> $ranks
     * @param list<string>       $existing every current tool name
     * @return list<string>
     */
    public static function targeted(array $plan, array $ranks, array $existing, int $n = self::TARGET_N): array
    {
        $have = array_flip($existing);
        $set  = array_fill_keys(array_merge($plan['matched'], $plan['core'], $plan['new']), true);
        foreach ($ranks as $tool => $rank) {
            if ($rank <= $n) {
                $set[$tool] = true;
            }
        }

        return array_values(array_filter(array_keys($set), static fn (string $t): bool => isset($have[$t]) && !in_array($t, self::IGNORED, true)));
    }

    /**
     * Splits a targeted list in the tools sent in full and the ones only listed by name (loaded on request with more_tools): a tool is sent in full when it is
     * in FULL_ALWAYS, in the user's top N, new (inside the grace period), or small (under INDEX_MIN chars); every other tool of the list is indexed.
     * The user's own usage decides, so a tool moves up to the full list as soon as it is used.
     *
     * @param list<string>        $names  the targeted tool names
     * @param array<string, int>  $ranks  tool → rank
     * @param list<string>        $new    tools inside the grace period
     * @param array<string, int>  $sizes  tool → declaration chars
     * @return array{full: list<string>, indexed: list<string>}
     */
    public static function split(array $names, array $ranks, array $new, array $sizes, int $n = self::TARGET_N): array
    {
        $full = [];
        $idx  = [];
        $isNew = array_flip($new);
        foreach ($names as $t) {
            $keep = in_array($t, self::FULL_ALWAYS, true) || ($ranks[$t] ?? PHP_INT_MAX) <= $n || isset($isNew[$t]) || ($sizes[$t] ?? 0) < self::INDEX_MIN;
            if ($keep) {
                $full[] = $t;
            } else {
                $idx[] = $t;
            }
        }

        return ['full' => $full, 'indexed' => $idx];
    }

    /** One short line from a tool description: its first sentence(s) — at least 35 chars, so "Creates a ROUTINE" gets its second sentence — cut at a word boundary. */
    public static function indexLine(string $description, int $max = self::INDEX_LINE): string
    {
        $d    = trim((string) preg_replace('/\s+/u', ' ', $description));
        $parts = preg_split('/(?<=[.!?])(?<!incl\.)(?<!e\.g\.)(?<!i\.e\.)(?<!etc\.)(?<!ca\.)\s+(?=[A-ZÆØÅ"(\x27])/u', $d) ?: [$d];
        $line = '';
        foreach ($parts as $p) {
            $line = $line === '' ? $p : $line . ' ' . $p;
            if (mb_strlen($line) >= 35) {
                break;
            }
        }
        $line = rtrim($line, '.:');
        if (mb_strlen($line) > $max) {
            $line = mb_substr($line, 0, $max);
            $cut  = mb_strrpos($line, ' ');
            $line = rtrim($cut !== false && $cut > $max * 0.5 ? mb_substr($line, 0, $cut) : $line, ' ,;:-—(') . '…';
        }

        return $line;
    }

    /**
     * The index of the tools that are not sent in full.
     *
     * @param list<string> $indexed
     * @param array<string, string> $descriptions tool → its description
     * @return array<string, string> tool → one line
     */
    public static function index(array $indexed, array $descriptions): array
    {
        $out = [];
        foreach ($indexed as $t) {
            if (isset($descriptions[$t])) {
                $out[$t] = self::indexLine($descriptions[$t]);
            }
        }

        return $out;
    }

    /**
     * The declaration of the escape hatch. With an index, it also lists the tools that are only named (load them by name); without, it is the plain unlock-everything.
     *
     * @param array<string, string> $index tool → one line
     * @return array<string, mixed>
     */
    public static function moreToolsDeclaration(array $index = []): array
    {
        $desc = 'Your tool list is a SHORTLIST for this message. If none of your tools clearly fits what the user asked (a different area of the app: routines and their notifications, mail, location history, '
            . 'bookkeeping, training, the home …), call this FIRST. Do NOT use a tool that only looks similar (above all: never change a setting the user did not ask about), and do not say you cannot do it.';
        $props = ['need' => ['type' => 'string', 'description' => 'What you want to do, in a few words.']];
        if ($index !== []) {
            $lines = [];
            foreach ($index as $tool => $line) {
                $lines[] = $tool . ' – ' . $line;
            }
            $desc .= ' These tools exist but are NOT loaded yet (you cannot call them until you load them): pass the ones you need in `names` and they are available from your next step, with their full instructions; '
                . 'without `names` EVERY tool is unlocked. Load them whenever the request fits one — never refuse or guess a tool. ' . implode('; ', $lines) . '.';
            $props['names'] = ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Names of the not-yet-loaded tools to load (from the list in this description).'];
        } else {
            $desc .= ' It unlocks every tool for the rest of this turn.';
        }

        return [
            'name'        => self::MORE_TOOLS,
            'description' => $desc,
            'parameters'  => ['type' => 'object', 'properties' => $props, 'required' => []],
        ];
    }

    /** Would this called tool have been in the set with a top N of $n? @param array{tool:string, rank:?int, matched:bool, core:bool, new:bool} $c */
    public static function covered(array $c, int $n): bool
    {
        return $c['matched'] || $c['core'] || $c['new'] || ($c['rank'] !== null && $c['rank'] <= $n);
    }
}
