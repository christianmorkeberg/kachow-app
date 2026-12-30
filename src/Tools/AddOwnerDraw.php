<?php

declare(strict_types=1);

namespace App\Tools;

use App\Data\BookkeepingAudit;
use App\Data\OwnerDraws;

/**
 * Tool: record an owner drawing (privat hævning) — money the user paid themselves out
 * of the business. For an enkeltmandsvirksomhed this is NOT a salary/expense and must
 * NOT be booked as one; it's a private withdrawal that doesn't affect profit or moms.
 */
final class AddOwnerDraw implements Tool
{
    public function __construct(
        private OwnerDraws $draws,
        private BookkeepingAudit $audit,
        private ?\App\Data\Books $books = null,
        private ?\Closure $mileageDeduction = null,   // (userId, from, to) → business driving deduction: Mileage::businessDeduction(...)
    ) {
    }

    public function name(): string
    {
        return 'add_owner_draw';
    }

    public function description(): string
    {
        return 'Records an owner DRAWING (privat hævning) — money the user paid THEMSELVES from the '
            . 'business ("I paid myself 15000", "jeg hævede 10000 til mig selv / min løn"). For an '
            . 'enkeltmandsvirksomhed this is a private withdrawal, NOT a deductible salary or expense — it '
            . 'does not reduce profit or moms, so never record owner pay via add_expense. Use this only for '
            . 'the owner paying themselves, not for real business costs. Amounts are DKK unless stated. '
            . 'KØREPENGE: when the user has taken out the mileage money for a period ("jeg har trukket kørepengene for 1. halvår"), call with kind "mileage" and period_from / period_to '
            . '(ask for the period if not said); amount is then optional and defaults to what is still owed for the period (business driving deduction − already drawn). '
            . 'The result says what is owed, drawn and left. Kørepenge carry no moms.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'amount'   => ['type' => 'number', 'description' => 'Amount the user paid themselves.'],
                'date'     => ['type' => 'string', 'description' => 'Date YYYY-MM-DD. Omit for today.'],
                'currency' => ['type' => 'string', 'description' => 'ISO currency, default DKK.'],
                'note'     => ['type' => 'string', 'description' => 'Optional short note.'],
                'kind'        => ['type' => 'string', 'enum' => ['mileage'], 'description' => 'mileage = the drawing is kørepenge for a period.'],
                'period_from' => ['type' => 'string', 'description' => 'kind mileage: first day of the period the kørepenge cover, YYYY-MM-DD.'],
                'period_to'   => ['type' => 'string', 'description' => 'kind mileage: last day of the period, YYYY-MM-DD.'],
            ],
            'required' => [],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        $mileage = null;
        $note    = isset($arguments['note']) ? trim((string) $arguments['note']) : '';
        $amount  = isset($arguments['amount']) && is_numeric($arguments['amount']) ? (float) $arguments['amount'] : null;
        if (($arguments['kind'] ?? '') === 'mileage') {
            if ($this->mileageDeduction === null) {
                return ['error' => 'Mileage is not available here.'];
            }
            $from = strtotime((string) ($arguments['period_from'] ?? ''));
            $to   = strtotime((string) ($arguments['period_to'] ?? ''));
            if (!$from || !$to || $from > $to) {
                return ['error' => 'Which period do the kørepenge cover? I need a first and a last day.'];
            }
            $from  = date('Y-m-d', $from);
            $to    = date('Y-m-d', $to);
            $owed  = (float) ($this->mileageDeduction)($userId, $from, $to);
            $paid  = $this->draws->mileagePaid($userId, $from, $to);
            $left  = round(max(0.0, $owed - ($paid ?? 0.0)), 2);
            $amount ??= $left;
            if ($amount <= 0) {
                return ['error' => 'Nothing is owed for that period: business driving deduction ' . number_format($owed, 2, '.', '') . ' kr, already drawn ' . number_format($paid ?? 0.0, 2, '.', '') . ' kr.'];
            }
            $label   = 'Kørepenge ' . date('d-m-Y', (int) strtotime($from)) . ' – ' . date('d-m-Y', (int) strtotime($to));
            $note    = $label . ($note !== '' ? ' · ' . $note : '');
            $mileage = ['kind' => 'mileage', 'from' => $from, 'to' => $to, 'owed_for_period' => $owed, 'already_drawn_before' => $paid, 'left_before' => $left];
        }
        if ($amount === null) {
            return ['error' => 'How much did you pay yourself?'];
        }
        if ($amount <= 0) {
            return ['error' => 'The amount should be greater than zero.'];
        }

        $date = isset($arguments['date']) && trim((string) $arguments['date']) !== ''
            ? (string) $arguments['date'] : OwnerDraws::today();
        $id = $this->draws->add(
            $userId,
            $amount,
            $date,
            (string) ($arguments['currency'] ?? 'DKK'),
            $note !== '' ? $note : null,
            $mileage['kind'] ?? null,
            $mileage['from'] ?? null,
            $mileage['to'] ?? null
        );
        $this->audit->log($userId, 'draw', $id, 'create', ['amount' => round($amount, 2), 'date' => $date] + ($mileage !== null ? ['mileage_from' => $mileage['from'], 'mileage_to' => $mileage['to']] : []));

        $out = [
            'recorded' => true,
            'id'       => $id,
            'note'     => 'Recorded as a private drawing (hævning) — not an expense, so it does not affect profit or moms.',
            '_render'  => $this->books?->overviewForPeriod($userId, 'this_month'),   // the Books card shows the running total in its draws module
        ];
        if ($mileage !== null) {
            $out['mileage'] = [
                'period' => $mileage['from'] . ' – ' . $mileage['to'], 'owed_for_period' => $mileage['owed_for_period'], 'drawn_before' => $mileage['already_drawn_before'],
                'drawn_now' => round($amount, 2), 'left_for_period' => round(max(0.0, $mileage['left_before'] - $amount), 2),
            ];
            $out['note'] = 'Recorded as kørepenge drawn for the period — a private drawing: the driving deduction is already in the profit and kørepenge carry no moms, so nothing changes there.';
            if ($mileage['already_drawn_before'] === null) {
                $out['warning'] = 'The period could not be stored on the drawing until the migration 2026-12-30_owner_draws_mileage.sql has been run; it is in the note meanwhile.';
            } elseif ($amount > $mileage['left_before'] + 0.5) {
                $out['warning'] = 'That is more than was owed for the period (' . number_format($mileage['left_before'], 2, '.', '') . ' kr left).';
            }
        }

        return $out;
    }
}
