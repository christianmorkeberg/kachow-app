<?php

declare(strict_types=1);

namespace App\Tools;

use App\Data\Income;
use App\Tools\GetExpenses;

/**
 * Tool: report recorded business income for a period — totals (net, moms, gross) per
 * currency, what's still outstanding (unpaid invoices), and a per-customer breakdown.
 * Renders a summary card.
 */
final class GetIncome implements Tool
{
    public function __construct(private Income $income, private ?\App\Data\Books $books = null, private ?\App\Data\EntryAttachments $attachments = null)
    {
    }

    /**
     * What files hang on an invoice: its own invoice file (file_ref) and any extra attachments (a timesheet, a contract).
     * Without this the assistant could not see them and answered "nothing is attached" (report #87).
     *
     * @return array{has_invoice_file: bool, attachments: list<array{id:int, name:string, mime:string}>}
     */
    private function files(int $userId, int $id): array
    {
        $row = $this->income->get($userId, $id);
        $att = $this->attachments?->listFor($userId, 'income', $id) ?? [];

        return [
            'has_invoice_file' => $row !== null && ($row['file_ref'] ?? null) !== null,
            'attachments'      => array_map(static fn (array $a): array => ['id' => $a['id'], 'name' => $a['name'], 'mime' => $a['mime']], $att),
        ];
    }

    public function name(): string
    {
        return 'get_income';
    }

    public function description(): string
    {
        return 'Reports the user\'s recorded business INCOME (invoices + revenue): net (ex-moms), moms '
            . '(output VAT), and gross totals for a period, plus outstanding unpaid invoices and a '
            . 'per-customer breakdown. Use for "how much have I invoiced this quarter", "what\'s my revenue '
            . 'this month", "hvor meget har jeg faktureret", "what\'s outstanding / hvem skylder mig". The app '
            . 'renders a summary card, so give a brief total rather than listing every invoice. Only booked '
            . 'income is counted in the TOTALS — unbooked DRAFTS are listed separately under '
            . '"open_drafts" with their ids, because a draft is not revenue until it is booked. If the '
            . 'user means an invoice that is still a draft, correct it with update_income using that id; '
            . 'never add a second entry for it. Each invoice in "items" says whether it has its own invoice file (has_invoice_file) and lists its extra attachments (attachments: e.g. the timesheet) — ' . 'use that to answer "is there a file / timesheet attached to the invoice"; do not claim nothing is attached without checking it. This is INCOME, not expenses (that is get_expenses).';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'period' => [
                    'type'        => 'string',
                    'enum'        => ['this_month', 'last_month', 'this_quarter', 'this_year', 'all'],
                    'description' => 'Which period. Defaults to this_quarter. Ignored if from/to given.',
                ],
                'from' => ['type' => 'string', 'description' => 'Start date YYYY-MM-DD (overrides period).'],
                'to'   => ['type' => 'string', 'description' => 'End date YYYY-MM-DD (overrides period).'],
            ],
            'required' => [],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        [$from, $to, $label] = GetExpenses::resolveRange(
            (string) ($arguments['period'] ?? 'this_quarter'),
            isset($arguments['from']) ? (string) $arguments['from'] : null,
            isset($arguments['to']) ? (string) $arguments['to'] : null
        );

        $s    = $this->income->summary($userId, $from, $to);
        // The Books card already holds the income module: it is shown instead of a card of its own.
        $custom = (isset($arguments['from']) && (string) $arguments['from'] !== '') || (isset($arguments['to']) && (string) $arguments['to'] !== '');
        $card   = $this->books?->overviewForPeriod($userId, (string) ($arguments['period'] ?? 'this_quarter'), $custom);
        // Drafts are deliberately outside the booked totals, but the assistant still has to SEE
        // them: without this, an entry it had just created read back as "not there" and it created
        // a duplicate for the same invoice (report #31).
        $drafts = $this->income->items($userId, $from, $to, 'draft', 20);

        return [
            'period'      => $label,
            'currencies'  => $s['currencies'],
            'outstanding' => $s['outstanding'],
            'by_customer' => $s['by_customer'],
            'count'       => $s['count'],
            'items'       => array_map(fn (array $i): array => [
                'id'         => $i['id'],
                'doc_number' => $i['doc_number'],
                'customer'   => $i['customer'],
                'date'       => $i['date'],
                'total'      => $i['total'],
                'currency'   => $i['currency'],
                'paid'       => $i['paid'],
            ] + $this->files($userId, (int) $i['id']), $s['items']),
            'open_drafts' => array_map(static fn (array $i): array => [
                'id'       => $i['id'],
                'customer' => $i['customer'],
                'date'     => $i['date'],
                'total'    => $i['total'],
                'ex_vat'   => $i['ex'],
                'currency' => $i['currency'],
            ], $drafts),
            'drafts_note' => $drafts === []
                ? 'No unbooked drafts in this period.'
                : 'NOT counted in the totals above — unbooked drafts. Correct one with update_income '
                    . '(use its id); the user books it with Confirm on the card.',
            '_render' => $card,   // null without Books: the model answers in words
        ];
    }
}
