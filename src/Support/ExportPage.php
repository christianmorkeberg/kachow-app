<?php

declare(strict_types=1);

namespace App\Support;

/**
 * One export (from ExportData::build) as a FILE: the printable page, an Excel workbook, a CSV or a PDF. Shared by api/export.php (the links) and the email
 * attachment, so what is previewed, downloaded and attached is the same document.
 */
final class ExportPage
{
    public const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /**
     * @param array<string, mixed> $built ExportData::build() result (no error)
     * @param array<string, mixed> $spec the export spec
     * @return array{body:string, mime:string, filename:string}
     */
    public static function render(array $built, array $spec, string $format, string $personName = ''): array
    {
        $lang   = ($spec['lang'] ?? 'da') === 'en' ? 'en' : 'da';
        $stamp  = \App\Support\LocalTime::today();
        $title  = trim((string) ($spec['title'] ?? ''));
        $base   = preg_replace('/[^a-z0-9_-]+/i', '', (string) ($spec['source'] ?? 'export')) ?: 'export';
        $extra  = is_array($built['meta'] ?? null) ? $built['meta'] : [];   // e.g. the period of a ledger; the user's own header lines come after
        foreach (is_array($spec['header'] ?? null) ? $spec['header'] : [] as $k => $v) {
            if (is_string($k) && (is_scalar($v) || $v === null)) {
                $extra[mb_substr($k, 0, 60)] = mb_substr((string) $v, 0, 160);
            }
        }
        $footer = mb_substr((string) ($spec['footer'] ?? ''), 0, 600);

        if (isset($built['sheet'])) {
            $opt  = $built['options'];
            $args = is_array($spec['args'] ?? null) ? $spec['args'] : [];
            $days = $built['sheet']['days'];
            // The period is the one asked for (from / to), not the first and last day that happened to have hours.
            $fromD = !empty($args['from']) && strtotime((string) $args['from']) ? (string) $args['from'] : $days[0]['date'];
            $toD   = !empty($args['to']) && strtotime((string) $args['to']) ? (string) $args['to'] : $days[count($days) - 1]['date'];
            $head  = [
                'title' => mb_substr($title, 0, 120), 'person' => mb_substr(trim((string) ($spec['from_name'] ?? '')), 0, 120) ?: $personName,
                'customer' => mb_substr((string) ($spec['customer'] ?? ''), 0, 120), 'job' => mb_substr((string) ($args['place'] ?? ''), 0, 120),
                'period' => date('d.m.Y', strtotime($fromD)) . ' – ' . date('d.m.Y', strtotime($toD)), 'made' => date('d.m.Y'), 'extra' => $extra,
            ];
            if ($format === 'csv' || $format === 'xlsx') {
                $rows = [];
                $lines = Timesheet::metaLines($head, $lang, $spec['labels'] ?? []);
                foreach ($lines as $k => $v) {
                    $rows[] = [$k, $v];
                }
                if ($lines !== []) {
                    $rows[] = [];
                }

                $all = array_merge($rows, Timesheet::csvRows($built['sheet'], $lang, $opt));
                if ($format === 'xlsx') {
                    return ['body' => Xlsx::build([['name' => $lang === 'da' ? 'Timeseddel' : 'Timesheet', 'rows' => $all]], $lang), 'mime' => self::XLSX, 'filename' => 'timesheet_' . $stamp . '.xlsx'];
                }

                return ['body' => self::csv($all), 'mime' => 'text/csv; charset=utf-8', 'filename' => 'timesheet_' . $stamp . '.csv'];
            }
            $html = Timesheet::html($built['sheet'], $lang, $head, $opt);

            return $format === 'pdf'
                ? ['body' => PdfRenderer::fromHtml($html), 'mime' => 'application/pdf', 'filename' => 'timesheet_' . $stamp . '.pdf']
                : ['body' => $html, 'mime' => 'text/html; charset=utf-8', 'filename' => 'timesheet_' . $stamp . '.html'];
        }

        if (isset($built['sections'])) {
            if ($format === 'xlsx') {
                // A cover sheet (what, period, date, key figures, what is in the book) and one sheet per section.
                $cover = $extra;
                $cover[$lang === 'da' ? 'Dato' : 'Date'] = date('d-m-Y');
                if ($personName !== '') {
                    $cover[$lang === 'da' ? 'Udarbejdet af' : 'Prepared by'] = $personName;
                }
                foreach (is_array($built['key'] ?? null) ? $built['key'] : [] as $k => $v) {
                    $cover[(string) $k] = (string) $v;
                }
                $sheets = [[
                    'name' => $lang === 'da' ? 'Forside' : 'Cover', 'title' => $title !== '' ? mb_substr($title, 0, 120) : DataExport::label((string) ($spec['source'] ?? 'Export')),
                    'meta' => $cover, 'labels' => $lang === 'da' ? ['Ark', 'Rækker'] : ['Sheet', 'Rows'], 'rows' => [], 'freeze' => false,
                ]];
                foreach ($built['sections'] as $sec) {
                    $sheets[] = ['name' => (string) (($sec['sheet'] ?? '') !== '' ? $sec['sheet'] : $sec['title']), 'title' => (string) $sec['title'], 'labels' => $sec['table']['labels'], 'rows' => $sec['table']['rows'], 'total' => $sec['table']['total'] ?? null];
                }
                $names = [];
                foreach (array_slice($sheets, 1) as $sh) {
                    $names[] = [$sh['name'], (string) count($sh['rows'])];
                }
                $sheets[0]['rows'] = $names;

                return ['body' => Xlsx::build($sheets, $lang), 'mime' => self::XLSX, 'filename' => $base . '_' . $stamp . '.xlsx'];
            }
            if ($format === 'csv') {
                $rows = [];
                foreach ($built['sections'] as $sec) {
                    $rows[] = [(string) $sec['title']];
                    $rows[] = $sec['table']['labels'];
                    foreach ($sec['table']['rows'] as $r) {
                        $rows[] = $r;
                    }
                    $rows[] = [];
                }

                return ['body' => self::csv($rows), 'mime' => 'text/csv; charset=utf-8', 'filename' => $base . '_' . $stamp . '.csv'];
            }
            $html = DataExport::html($title !== '' ? mb_substr($title, 0, 120) : DataExport::label((string) ($spec['source'] ?? 'Export')), ['sections' => $built['sections']],
                $extra + [$lang === 'da' ? 'Dato' : 'Date' => date('d.m.Y')], $footer, $lang);

            return $format === 'pdf'
                ? ['body' => PdfRenderer::fromHtml($html), 'mime' => 'application/pdf', 'filename' => $base . '_' . $stamp . '.pdf']
                : ['body' => $html, 'mime' => 'text/html; charset=utf-8', 'filename' => $base . '_' . $stamp . '.html'];
        }

        if ($format === 'xlsx') {
            return ['body' => Xlsx::build([[
                'name' => $title !== '' ? $title : DataExport::label((string) ($spec['source'] ?? 'Export')), 'title' => $title !== '' ? mb_substr($title, 0, 120) : DataExport::label((string) ($spec['source'] ?? 'Export')),
                'meta' => $extra, 'labels' => $built['labels'], 'rows' => $built['rows'], 'total' => $built['total'],
            ]], $lang), 'mime' => self::XLSX, 'filename' => $base . '_' . $stamp . '.xlsx'];
        }
        if ($format === 'csv') {
            $rows = [];
            foreach ($extra as $k => $v) {
                if ($v !== '') {
                    $rows[] = [$k, $v];
                }
            }
            if ($rows !== []) {
                $rows[] = [];
            }
            $rows[] = $built['labels'];
            foreach ($built['rows'] as $r) {
                $rows[] = $r;
            }
            if ($built['total'] !== null) {
                $rows[] = $built['total'];
            }

            return ['body' => self::csv($rows), 'mime' => 'text/csv; charset=utf-8', 'filename' => $base . '_' . $stamp . '.csv'];
        }
        $html = DataExport::html(
            $title !== '' ? mb_substr($title, 0, 120) : DataExport::label((string) ($spec['source'] ?? 'Export')),
            ['columns' => $built['columns'], 'labels' => $built['labels'], 'rows' => $built['rows'], 'total' => $built['total']],
            $extra + [$lang === 'da' ? 'Dato' : 'Date' => date('d.m.Y')],
            $footer,
            $lang
        );

        return $format === 'pdf'
            ? ['body' => PdfRenderer::fromHtml($html), 'mime' => 'application/pdf', 'filename' => $base . '_' . $stamp . '.pdf']
            : ['body' => $html, 'mime' => 'text/html; charset=utf-8', 'filename' => $base . '_' . $stamp . '.html'];
    }

    /** Excel-friendly CSV: semicolon, UTF-8 BOM. @param list<list<string>> $rows */
    private static function csv(array $rows): string
    {
        $out = fopen('php://memory', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $r) {
            fputcsv($out, $r, ';');
        }
        rewind($out);
        $s = (string) stream_get_contents($out);
        fclose($out);

        return $s;
    }
}
