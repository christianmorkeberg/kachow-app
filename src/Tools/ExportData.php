<?php

declare(strict_types=1);

namespace App\Tools;

use App\Data\Users;
use App\Support\AppUrl;
use App\Support\DataExport;
use App\Support\ExportPage;
use App\Support\Timesheet;

/**
 * Tool: export what one of the read tools returns as a file the user can send on — a CSV, or a printable page (save as PDF). The tool names
 * the read tool and its arguments; this runs it once (to check there is something and say what), and api/export.php runs it again when the
 * link is opened, so nothing is stored. layout "timesheet" turns work-clock sessions into hours per day with a total, for a customer.
 */
final class ExportData implements Tool
{
    /** The read tools whose results may be exported. */
    public const SOURCES = [
        'get_work_hours', 'get_work_log', 'get_expenses', 'get_income', 'get_mileage', 'get_trips', 'get_stays', 'get_workout_history',
        'get_calendar_events', 'get_vinyls', 'get_books', 'get_wishlist', 'get_shopping_list', 'get_owner_draws', 'get_moms', 'get_cash',
        'get_thermostat_probe', 'get_ledger', 'get_trial_balance', 'get_balance_sheet',
        'get_invoice_overview', 'get_moms_by_quarter', 'get_budget', 'get_loan_pack', 'list_udlaeg',
    ];

    /** Export options the model sometimes puts inside args by mistake. */
    private const OPTIONS = ['break_minutes', 'break_after_hours', 'round_minutes', 'customer', 'from_name', 'signature', 'language', 'layout', 'title', 'labels', 'header',
        'footer', 'show_total', 'show_heading', 'show_notes', 'where', 'sort_by', 'sort_desc', 'group_by', 'group_period', 'total_columns', 'calc', 'limit', 'show_columns'];

    private ?ToolRegistry $registry = null;

    public function __construct(private ?Users $users = null)
    {
    }

    public function setRegistry(ToolRegistry $registry): void
    {
        $this->registry = $registry;
    }

    public function name(): string
    {
        return 'export_data';
    }

    public function description(): string
    {
        return 'Exports what a read tool returns as a download: a CSV and a printable page (open it, then print / save as PDF). Give the read tool (source) and the SAME '
            . 'arguments you would give it to fetch the data (args — dates, place, category …). Use for "export / download / send me / make a file of …" work hours, the work log, '
            . 'expenses, income, mileage, trips, workouts, calendar, vinyls, books, wishlist, shopping list, and the thermostat probe samples (source get_thermostat_probe, args {hours}). '
            . 'TIMESHEET ("timeseddel", hours per day for a customer): source get_work_hours with layout "timesheet" (place = the workplace / customer; break_minutes when a lunch break was '
            . 'deducted on the invoice; round_minutes only if asked). Returns the links; the user sees a preview card with PDF / Excel (xlsx_url) buttons, so say in one line what the file contains and '
            . 'do not paste the links. To EMAIL it: draft_email / send_email with attach_export_url = the pdf_url (or xlsx_url / csv_url). Everything else is OPTIONAL — build exactly what the user '
            . 'describes (labels, columns, where, calc, sort, group, total row, header lines, footer, signature); on a timesheet the automatic lines can be changed or deleted too. When the '
            . 'user wants something changed or removed, do it with these options; never say it is not possible. Sources: ' . implode(', ', self::SOURCES) . '.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'source'        => ['type' => 'string', 'enum' => self::SOURCES, 'description' => 'The read tool whose result to export.'],
                'args'          => ['type' => 'object', 'description' => 'That tool\'s arguments, e.g. {"from":"2026-10-01","to":"2026-10-31","place":"Office"}.'],
                'layout'        => ['type' => 'string', 'enum' => ['table', 'timesheet'], 'description' => 'table (default: one row per record) or timesheet (get_work_hours only: hours per day + total).'],
                'columns'       => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Table: only these columns, in this order.'],
                'title'         => ['type' => 'string', 'description' => 'Heading of the printed page (timesheet default "Timeseddel"). Not the sender — that is from_name.'],
                'customer'      => ['type' => 'string', 'description' => 'Customer name on the printed timesheet.'],
                'from_name'     => ['type' => 'string', 'description' => 'Timesheet: who the sheet is from ("Navn"), e.g. the user\'s company. Default: the profile name.'],
                'signature'     => ['type' => 'boolean', 'description' => 'Timesheet: add a signature line. Default false — only when asked.'],
                'round_minutes' => ['type' => 'integer', 'description' => 'Timesheet: round each day to the nearest 5, 10, 15 or 30 minutes (0 = exact, default).'],
                'break_minutes' => ['type' => 'integer', 'description' => 'Timesheet: lunch break to deduct on days over break_after_hours (e.g. 30) — when the user says a break was deducted on the invoice.'],
                'break_after_hours' => ['type' => 'number', 'description' => 'Timesheet: the break is deducted only on days with MORE than this many hours. Default 4.'],
                'language'      => ['type' => 'string', 'enum' => ['da', 'en'], 'description' => 'Language of the fixed words (Total, Count, headings) and of decimal commas. Default da.'],
                'labels'        => ['type' => 'object', 'description' => 'Rename headings {column: new heading}. Timesheet: date, weekday, times, break, hours, decimal, notes, total, and the top lines person, customer, job, period.'],
                'header'        => ['type' => 'object', 'description' => 'Lines above the table {"Customer":"X"}. Timesheet: a label equal to an automatic line (Navn, Kunde, Arbejdssted, Periode — or person, customer, job, period) REPLACES its value; an EMPTY value DELETES the line.'],
                'show_heading'  => ['type' => 'boolean', 'description' => 'Timesheet: false removes the big heading. Default true.'],
                'show_notes'    => ['type' => 'boolean', 'description' => 'Timesheet: false removes the automatic notes under the table. Default true.'],
                'footer'        => ['type' => 'string', 'description' => 'A note printed under the table.'],
                'show_total'    => ['type' => 'boolean', 'description' => 'false = no total row. Default: a timesheet has one; a table only when total_columns is set.'],
                'where'         => ['type' => 'object', 'description' => 'Table: keep rows where column = value, e.g. {"category":"travel"}.'],
                'sort_by'       => ['type' => 'string', 'description' => 'Table: column to sort by.'],
                'sort_desc'     => ['type' => 'boolean', 'description' => 'Table: sort descending.'],
                'group_by'      => ['type' => 'string', 'description' => 'Table: one row per value of this column (with a count and the sums of total_columns).'],
                'group_period'  => ['type' => 'string', 'enum' => ['day', 'week', 'month'], 'description' => 'With group_by on a date column: group by day, week or month.'],
                'total_columns' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Table: numeric columns to sum (adds a total row; per group when grouping); may name calc_1, calc_2 …'],
                'calc'          => ['type' => 'array', 'description' => 'Table: calculated columns calc_1, calc_2 …: value = column / divide × multiply.', 'items' => ['type' => 'object', 'properties' => [
                    'label' => ['type' => 'string'], 'column' => ['type' => 'string'], 'divide' => ['type' => 'number'], 'multiply' => ['type' => 'number'],
                ]]],
                'limit'         => ['type' => 'integer', 'description' => 'Table: at most this many rows.'],
                'show_columns'  => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Timesheet: columns after the date, from weekday, times, break, hours, decimal, notes. Default: weekday, times, hours, decimal (+ break when deducted).'],
            ],
            'required' => ['source'],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        $source = (string) ($arguments['source'] ?? '');
        if (!in_array($source, self::SOURCES, true)) {
            return ['error' => 'source must be one of: ' . implode(', ', self::SOURCES)];
        }
        $args = is_array($arguments['args'] ?? null) ? $arguments['args'] : [];
        // The model sometimes puts the export's own options inside args; they are not the source tool's arguments.
        foreach (self::OPTIONS as $own) {
            if (array_key_exists($own, $args)) {
                $arguments[$own] ??= $args[$own];
                unset($args[$own]);
            }
        }
        $spec = [
            'source'   => $source,
            'args'     => $args,
            'layout'   => ($arguments['layout'] ?? 'table') === 'timesheet' ? 'timesheet' : 'table',
            'columns'  => array_values(array_filter(array_map('strval', (array) ($arguments['columns'] ?? [])), static fn (string $c): bool => $c !== '')),
            'title'    => trim((string) ($arguments['title'] ?? '')),
            'customer' => trim((string) ($arguments['customer'] ?? '')),
            'from_name' => trim((string) ($arguments['from_name'] ?? '')),
            'signature' => (bool) ($arguments['signature'] ?? false),
            'round'    => (int) ($arguments['round_minutes'] ?? 0),
            'break'    => max(0, (int) ($arguments['break_minutes'] ?? 0)),
            'break_over' => (int) round(max(0.0, (float) ($arguments['break_after_hours'] ?? 4)) * 60),
            'lang'     => ($arguments['language'] ?? 'da') === 'en' ? 'en' : 'da',
            'labels'   => self::map($arguments['labels'] ?? null),
            'header'   => self::map($arguments['header'] ?? null),
            'footer'   => trim((string) ($arguments['footer'] ?? '')),
            'total'    => array_key_exists('show_total', $arguments) ? (bool) $arguments['show_total'] : null,
            'heading'  => array_key_exists('show_heading', $arguments) ? (bool) $arguments['show_heading'] : null,
            'notes'    => array_key_exists('show_notes', $arguments) ? (bool) $arguments['show_notes'] : null,
            'where'    => self::map($arguments['where'] ?? null),
            'sort_by'  => trim((string) ($arguments['sort_by'] ?? '')),
            'sort_desc' => (bool) ($arguments['sort_desc'] ?? false),
            'group_by' => trim((string) ($arguments['group_by'] ?? '')),
            'group_period' => in_array($arguments['group_period'] ?? '', ['day', 'week', 'month'], true) ? $arguments['group_period'] : '',
            'total_columns' => array_values(array_filter(array_map('strval', (array) ($arguments['total_columns'] ?? [])), static fn (string $c): bool => $c !== '')),
            'calc'     => array_values(array_filter((array) ($arguments['calc'] ?? []), 'is_array')),
            'limit'    => max(0, (int) ($arguments['limit'] ?? 0)),
            'show'     => array_values(array_filter(array_map('strval', (array) ($arguments['show_columns'] ?? [])), static fn (string $c): bool => $c !== '')),
        ];
        // Empty options stay out of the link.
        $spec = array_filter($spec, static fn ($v, $k): bool => in_array($k, ['total', 'heading', 'notes'], true) ? $v !== null : ($v !== [] && $v !== '' && $v !== null && $v !== 0 && $v !== false), ARRAY_FILTER_USE_BOTH);
        $spec += ['args' => $args];
        if ($spec['layout'] === 'timesheet' && $source !== 'get_work_hours') {
            return ['error' => 'the timesheet layout needs source get_work_hours'];
        }
        if ($this->registry === null) {
            return ['error' => 'export is not available here'];
        }

        $built = self::build($this->registry, $spec, $userId);
        if (isset($built['error'])) {
            return ['error' => $built['error']];
        }
        $base = AppUrl::base() . '/api/export.php?spec=' . rawurlencode(json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $csvUrl   = $base . '&format=csv';
        $xlsxUrl  = $base . '&format=xlsx';
        $printUrl = $base . '&format=html';
        $pdfUrl   = $base . '&format=pdf';
        $lang     = $spec['lang'];
        $line     = $spec['layout'] === 'timesheet'
            ? $built['summary']['days'] . ($lang === 'da' ? ' dage · ' : ' days · ') . $built['summary']['total']
            : (isset($built['sections']) ? $built['summary']['sections'] . ($lang === 'da' ? ' afsnit' : ' sections') : $built['summary']['rows'] . ($lang === 'da' ? ' rækker' : ' rows'));

        return [
            'source' => $source, 'layout' => $spec['layout'], 'summary' => $built['summary'], 'csv_url' => $csvUrl, 'xlsx_url' => $xlsxUrl, 'print_url' => $printUrl, 'pdf_url' => $pdfUrl,
            '_render' => [
                'kind' => 'export_preview', 'title' => ((string) ($spec['title'] ?? '')) !== '' ? $spec['title'] : ($spec['layout'] === 'timesheet' ? ($lang === 'da' ? 'Timeseddel' : 'Timesheet') : DataExport::label($source)),
                'summary' => $line, 'print_url' => $printUrl, 'pdf_url' => $pdfUrl, 'xlsx_url' => $xlsxUrl,
            ] + (isset($built['sections']) ? [] : ['csv_url' => $csvUrl]),   // a whole statement pack (several tables): PDF and Excel; a single table also has CSV
        ];
    }

    /**
     * An export link (as this tool returns them) as a file to attach to an email: the same spec re-run for this user, as a PDF (or CSV when the
     * link says so). Only this site's export.php links are accepted.
     *
     * @return array{filename:string, mime:string, data:string}|array{error:string}
     */
    public function attachment(string $url, int $userId): array
    {
        if ($this->registry === null) {
            return ['error' => 'export is not available here'];
        }

        return self::attachmentFromUrl($this->registry, $url, $userId, $this->users !== null ? (string) ($this->users->findById($userId)['name'] ?? '') : '');
    }

    /** @return array{filename:string, mime:string, data:string}|array{error:string} */
    public static function attachmentFromUrl(ToolRegistry $registry, string $url, int $userId, string $personName = ''): array
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || !str_ends_with((string) ($parts['path'] ?? ''), '/api/export.php')) {
            return ['error' => 'that is not an export link'];
        }
        parse_str((string) ($parts['query'] ?? ''), $q);
        $spec = json_decode((string) ($q['spec'] ?? ''), true);
        if (!is_array($spec) || strlen((string) $q['spec']) > 4000) {
            return ['error' => 'that export link is not valid'];
        }
        $built = self::build($registry, $spec, $userId);
        if (isset($built['error'])) {
            return ['error' => (string) $built['error']];
        }
        $file = ExportPage::render($built, $spec, in_array($q['format'] ?? 'pdf', ['csv', 'xlsx'], true) ? (string) $q['format'] : 'pdf', $personName);
        if (strlen($file['body']) > 8 * 1024 * 1024) {
            return ['error' => 'the file is too large to attach'];
        }

        return ['filename' => $file['filename'], 'mime' => explode(';', $file['mime'])[0], 'data' => $file['body']];
    }

    /** @return array<string, string> a string map, scalars only */
    private static function map(mixed $v): array
    {
        $out = [];
        foreach (is_array($v) ? $v : [] as $k => $x) {
            if (is_string($k) && $k !== '' && is_scalar($x)) {
                $out[$k] = (string) $x;
            }
        }

        return $out;
    }

    /**
     * Runs the source and shapes it; shared by the tool (a preview) and api/export.php (the file).
     *
     * @param array<string, mixed> $spec
     * @return array{error?:string, summary?:array<string,mixed>, rows?:list<list<string>>, columns?:list<string>, sheet?:array<string,mixed>, needs_fix?:array<int,mixed>}
     */
    public static function build(ToolRegistry $registry, array $spec, int $userId): array
    {
        if (!in_array($spec['source'] ?? '', self::SOURCES, true)) {
            return ['error' => 'unknown source'];
        }
        $args = is_array($spec['args'] ?? null) ? $spec['args'] : [];
        if (in_array($spec['source'], ['get_thermostat_probe', 'get_ledger', 'get_loan_pack'], true)) {
            $args['_export'] = true;   // the whole log as rows, not just the 60 the model is shown
        }
        $result = $registry->dispatch((string) $spec['source'], $args, $userId, 'export');
        if (isset($result['error'])) {
            return ['error' => (string) $result['error']];
        }

        if (($spec['layout'] ?? 'table') === 'timesheet') {
            $sheet = Timesheet::build(is_array($result['sessions'] ?? null) ? $result['sessions'] : [], (int) ($spec['round'] ?? 0), [], (int) ($spec['break'] ?? 0), (int) ($spec['break_over'] ?? 240));
            if ($sheet['days'] === []) {
                return ['error' => 'no clocked hours in that period'];
            }

            return [
                'sheet'     => $sheet,
                'options'   => ['show' => $spec['show'] ?? [], 'labels' => $spec['labels'] ?? [], 'total' => $spec['total'] ?? true, 'heading' => $spec['heading'] ?? true, 'notes' => $spec['notes'] ?? true, 'footer' => (string) ($spec['footer'] ?? ''), 'signature' => !empty($spec['signature'])],
                'needs_fix' => $result['needs_fix'] ?? [],
                'summary'   => [
                    'days' => count($sheet['days']), 'total' => Timesheet::hm($sheet['total_minutes']), 'total_decimal' => Timesheet::decimal($sheet['total_minutes'], (string) ($spec['lang'] ?? 'da')),
                    'rounded_to' => $sheet['round'], 'break_deducted_days' => count(array_filter($sheet['days'], static fn (array $d): bool => $d['break'] > 0)), 'needs_fix' => $result['needs_fix'] ?? [],
                ],
            ];
        }

        if (is_array($result['sections'] ?? null)) {   // several tables in one document (the loan pack)
            $sections = [];
            foreach ($result['sections'] as $sec) {
                $t = DataExport::table(['rows' => $sec['rows']]);
                if ($t === null || $t['rows'] === []) {
                    continue;
                }
                $sections[] = ['title' => (string) $sec['title'], 'sheet' => (string) ($sec['sheet'] ?? ''), 'table' => DataExport::shape($t, ['labels' => $sec['labels'] ?? []], (string) ($spec['lang'] ?? 'da'))];
            }
            if ($sections === []) {
                return ['error' => 'nothing to export for that request'];
            }

            return ['sections' => $sections, 'key' => is_array($result['key'] ?? null) ? $result['key'] : [], 'year' => (int) ($result['aar'] ?? 0), 'meta' => ['Periode' => (string) ($result['periode'] ?? '')] + (isset($result['momsgrundlag']) ? ['Moms' => (string) $result['momsgrundlag']] : []), 'summary' => ['rows' => array_sum(array_map(static fn (array $s): int => count($s['table']['rows']), $sections)), 'sections' => count($sections)]];
        }

        $table = DataExport::table($result, null, $spec['columns'] ?? null);
        if ($table === null || $table['rows'] === []) {
            return ['error' => 'nothing to export for that request'];
        }
        $shaped = DataExport::shape($table, [
            'where' => $spec['where'] ?? [], 'calc' => $spec['calc'] ?? [], 'sort_by' => $spec['sort_by'] ?? '', 'sort_desc' => !empty($spec['sort_desc']),
            'group_by' => $spec['group_by'] ?? '', 'group_period' => $spec['group_period'] ?? '', 'total_columns' => $spec['total_columns'] ?? [],
            'labels' => $spec['labels'] ?? [], 'limit' => $spec['limit'] ?? 0, 'total' => $spec['total'] ?? null,
        ], (string) ($spec['lang'] ?? 'da'));
        if ($shaped['rows'] === []) {
            return ['error' => 'no rows match those filters'];
        }

        $meta = [];
        if (isset($result['periode']) && is_string($result['periode'])) {
            $meta['Periode'] = $result['periode'];
        } elseif (isset($result['pr_dato']) && is_string($result['pr_dato'])) {
            $meta['Pr. dato'] = \App\Support\Kr::date($result['pr_dato']);
        }

        return $shaped + ['meta' => $meta, 'summary' => [
            'rows' => count($shaped['rows']), 'columns' => $shaped['columns'], 'headings' => $shaped['labels'], 'total_row' => $shaped['total'],
            'source_columns' => $table['columns'], // the names where / sort_by / group_by / total_columns / calc / labels refer to
        ]];
    }
}
