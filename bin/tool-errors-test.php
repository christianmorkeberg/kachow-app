<?php

declare(strict_types=1);

/**
 * The tool errors Insights showed most often (2026-12-15), each fixed where the model's input could be read after all: calendar times and attendees,
 * a plan exercise copied with its prescription, and tool names the model made up. No network, no database:
 *   php bin/tool-errors-test.php
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Data\Calendar;
use App\Tools\RemovePlanExercise;
use App\Tools\Tool;
use App\Tools\ToolRegistry;

$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$label}\n"; }
    else     { $fail++; echo "  ✗ {$label}" . ($detail !== '' ? "  ({$detail})" : '') . "\n"; }
}

echo "1) calendar times Google rejected as \"Invalid start time\"\n";
$ref = '2026-12-15T13:00:00+01:00';
foreach ([
    ['2026-12-15 14:00', null, '2026-12-15T14:00:00'],
    ['2026-12-15T14:00', null, '2026-12-15T14:00:00'],
    ['2026-12-15T14:00+0100', null, '2026-12-15T14:00:00+01:00'],
    ['2026-12-15T14:00:00Z', null, '2026-12-15T14:00:00Z'],
    ['2026-12-15T14:00:00+01:00', null, '2026-12-15T14:00:00+01:00'],
    ['15:30', $ref, '2026-12-15T15:30:00'],
    ['9:05', $ref, '2026-12-15T09:05:00'],
    ['2026-12-16', $ref, '2026-12-16T13:00:00'],
    ['2026-12-16', null, '2026-12-16'],
] as [$in, $r, $want]) {
    $got = Calendar::normalizeDateTime($in, $r);
    check(sprintf('%-26s → %s', '"' . $in . '"' . ($r ? ' (event at 13:00)' : ''), $want), $got === $want, $got);
}
check('only the start moved: the 90-minute duration is kept',
    Calendar::shiftedEnd('2026-12-15T15:00:00', 'Europe/Copenhagen', '2026-12-15T13:00:00+01:00', '2026-12-15T14:30:00+01:00') === '2026-12-15T16:30:00+01:00');
check('a zero-length event gives no shifted end', Calendar::shiftedEnd('2026-12-15T15:00:00', 'Europe/Copenhagen', $ref, $ref) === null);

echo "2) attendees (copying the event's own {email, response_status} used to send \"Array\")\n";
[$ok, $bad] = Calendar::attendeeEmails(['a@example.com', ['email' => 'b@example.com', 'response_status' => 'accepted'], 'Alex <c@example.com>', 'Alex', '', 'a@example.com']);
check('emails, attendee objects and "Name <email>" are read; duplicates dropped', $ok === ['a@example.com', 'b@example.com', 'c@example.com'], json_encode($ok));
check('a bare name is reported, not sent', $bad === ['Alex'], json_encode($bad));
check('the error tells the model what to pass', str_contains(Calendar::notEmailsError($bad), '"email"'));

echo "3) removing a plan exercise named with its prescription\n";
$items = [['id' => 1, 'exercise' => 'Shoulder press'], ['id' => 2, 'exercise' => 'Squat'], ['id' => 3, 'exercise' => 'Front squat']];
check('exact name, any case', (RemovePlanExercise::match($items, 'squat')['id'] ?? 0) === 2);
check('"Shoulder press — 3×5 @ 30 kg" finds Shoulder press', (RemovePlanExercise::match($items, 'Shoulder press — 3×5 @ 30 kg')['id'] ?? 0) === 1);
check('"Shoulder press 3x5" finds it too', (RemovePlanExercise::match($items, 'Shoulder press 3x5')['id'] ?? 0) === 1);
check('"Shoulder press (30 kg)" finds it too', (RemovePlanExercise::match($items, 'Shoulder press (30 kg)')['id'] ?? 0) === 1);
check('an exercise not in the plan matches nothing', RemovePlanExercise::match($items, 'Bench press') === null);

echo "4) a tool name the model made up gets the real ones suggested\n";
$reg = new ToolRegistry();
foreach (['get_call_log', 'get_expenses', 'add_expense', 'get_work_balance', 'set_work_schedule', 'get_work_hours', 'get_weather_forecast'] as $n) {
    $reg->register(new class ($n) implements Tool {
        public function __construct(private string $n) {}
        public function name(): string { return $this->n; }
        public function description(): string { return ''; }
        public function parameters(): array { return ['type' => 'object', 'properties' => []]; }
        public function execute(array $arguments, int $userId): array { return []; }
    });
}
check('get_get_call_log_or_similar → get_call_log first', ($reg->similarNames('get_get_call_log_or_similar')[0] ?? '') === 'get_call_log', json_encode($reg->similarNames('get_get_call_log_or_similar')));
check('get_get_expenses_drafts → get_expenses first', ($reg->similarNames('get_get_expenses_drafts')[0] ?? '') === 'get_expenses', json_encode($reg->similarNames('get_get_expenses_drafts')));
check('get_work_schedule → set_work_schedule among the suggestions', in_array('set_work_schedule', $reg->similarNames('get_work_schedule'), true), json_encode($reg->similarNames('get_work_schedule')));
try {
    $reg->dispatch('get_get_call_log_or_similar', [], 1);
    check('dispatching an unknown tool throws', false);
} catch (InvalidArgumentException $e) {
    check('the error names the suggestion', str_contains($e->getMessage(), 'Did you mean: get_call_log'), $e->getMessage());
}
check('a name with nothing in common suggests nothing', $reg->similarNames('frobnicate') === []);

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail > 0 ? 1 : 0);
