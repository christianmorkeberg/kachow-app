<?php

declare(strict_types=1);

namespace App\Tools;

use App\Data\WorkoutPlans;
use App\Support\TextMatch;

/**
 * Tool: remove an exercise from a day's workout plan.
 */
final class RemovePlanExercise implements Tool
{
    public function __construct(private WorkoutPlans $plans)
    {
    }

    public function name(): string
    {
        return 'remove_plan_exercise';
    }

    public function description(): string
    {
        return "Removes an exercise from a day's workout plan. Match the exercise name from the "
            . 'plan. Date is YYYY-MM-DD; omit for today.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'exercise' => ['type' => 'string', 'description' => 'The planned exercise to remove.'],
                'date'     => ['type' => 'string', 'description' => 'Date YYYY-MM-DD. Omit for today.'],
            ],
            'required' => ['exercise'],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        $exercise = trim((string) ($arguments['exercise'] ?? ''));
        if ($exercise === '') {
            return ['error' => 'Which exercise should I remove?'];
        }
        $date   = CreateWorkoutPlan::resolveDate($arguments['date'] ?? null);
        $planId = $this->plans->planIdForDate($userId, $date);
        if ($planId === null) {
            return ['error' => 'There is no workout planned for ' . $date . '.'];
        }

        $items = $this->plans->itemsForPlan($planId);
        $row   = self::match($items, $exercise);
        if ($row === null || !$this->plans->removeItem($userId, (int) $row['id'])) {
            return ['error' => "\"{$exercise}\" isn't in the plan for {$date}. Its exercises: "
                . implode(', ', array_map(static fn (array $r): string => (string) $r['exercise'], $items)) . '.'];
        }
        $exercise = (string) $row['exercise'];

        return ['removed' => $exercise, 'date' => $date, '_render' => $this->plans->cardForDate($userId, $date)];
    }

    /**
     * The plan row an exercise name means: exact (any case) first, then the name with a copied prescription cut off ("Skulderpres — 3×5 @ 30 kg"), then a
     * normalised match — only when exactly one row fits, so it never removes the wrong one.
     *
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>|null
     */
    public static function match(array $items, string $exercise): ?array
    {
        $bare = trim((string) preg_replace('/\s+[—–-]\s+.*$|\s*\(.*\)\s*$|\s+\d+\s*[×x]\s*\d+.*$/u', '', $exercise));
        foreach ([$exercise, $bare] as $q) {
            foreach ($items as $row) {
                if ($q !== '' && mb_strtolower((string) $row['exercise']) === mb_strtolower($q)) {
                    return $row;
                }
            }
        }
        $n    = TextMatch::normalize($bare);
        $hits = array_values(array_filter($items, static fn (array $r): bool => $n !== '' && TextMatch::normalize((string) $r['exercise']) === $n));

        return count($hits) === 1 ? $hits[0] : null;
    }
}
