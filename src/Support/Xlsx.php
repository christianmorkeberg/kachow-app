<?php

declare(strict_types=1);

namespace App\Support;

/**
 * A minimal Excel workbook (.xlsx) writer — no library. An .xlsx file is a zip of small XML files; this writes just what the exports need: sheets of
 * text, numbers and dates, a bold header row that stays put when scrolling, column widths, a bold total row, and landscape page setup.
 * Cells arrive as the display strings the exports already use ("1234,56", "09-03-2026"); numbers and dates are written as REAL numbers and dates
 * (so Excel can sum them, whatever the language of the computer), everything else as text. Text is never a formula: it is written as an inline string.
 */
final class Xlsx
{
    private const S_DEFAULT = 0;
    private const S_HEAD    = 1;
    private const S_TITLE   = 2;
    private const S_MONEY   = 3;
    private const S_DATE    = 4;
    private const S_BOLD    = 5;
    private const S_BMONEY  = 6;
    private const S_BDATE   = 7;

    /**
     * @param list<array{name:string, title?:string, meta?:array<string,string>, labels?:list<string>, rows:list<list<string>>, total?:?list<string>, freeze?:bool}> $sheets
     * @param string $lang 'da' (decimal comma, thousands dot) or 'en' (decimal point) — how number cells are read
     * @return string the file's bytes
     */
    public static function build(array $sheets, string $lang = 'da'): string
    {
        if ($sheets === []) {
            $sheets = [['name' => 'Sheet1', 'rows' => []]];
        }
        $names = [];
        foreach ($sheets as $i => $s) {
            $sheets[$i]['name'] = self::sheetName((string) ($s['name'] ?? ''), $names, $i + 1);
            $names[]            = $sheets[$i]['name'];
        }

        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        if ($tmp === false) {
            throw new \RuntimeException('no temp file for the workbook');
        }
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('cannot create the workbook');
        }
        $zip->addFromString('[Content_Types].xml', self::contentTypes(count($sheets)));
        $zip->addFromString('_rels/.rels', self::xml('<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>'));
        $zip->addFromString('xl/workbook.xml', self::workbook($names));
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRels(count($sheets)));
        $zip->addFromString('xl/styles.xml', self::styles());
        foreach ($sheets as $i => $s) {
            $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', self::sheet($s, $lang));
        }
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }

    /** One display string as a typed cell value: ['n', float|int, money?] a number, ['d', serial] a date, ['s', text]. */
    public static function classify(string $v, string $lang = 'da'): array
    {
        $t = trim($v);
        if ($t === '') {
            return ['s', ''];
        }
        // dates: 09-03-2026, 09.03.2026, 2026-03-09
        if (preg_match('/^(\d{2})[-.](\d{2})[-.](\d{4})$/', $t, $m) === 1 && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return ['d', self::serial((int) $m[3], (int) $m[2], (int) $m[1])];
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $t, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return ['d', self::serial((int) $m[1], (int) $m[2], (int) $m[3])];
        }
        $re = $lang === 'en'
            ? '/^-?(\d{1,3}(,\d{3})+|\d+)(\.\d+)?$/'
            : '/^-?(\d{1,3}(\.\d{3})+|\d+)(,\d+)?$/';
        if (preg_match($re, $t) !== 1) {
            return ['s', $v];
        }
        $int = ltrim($t, '-');
        if (preg_match('/^0\d/', $int) === 1 || strlen(preg_replace('/\D/', '', $t) ?? '') > 15) {
            return ['s', $v];   // "007", a long id: text, so nothing is lost
        }
        $plain = $lang === 'en' ? str_replace(',', '', $t) : str_replace(['.', ','], ['', '.'], $t);
        $hasDec = $lang === 'en' ? str_contains($t, '.') : str_contains($t, ',');

        return ['n', (float) $plain, $hasDec];
    }

    private static function serial(int $y, int $m, int $d): int
    {
        return (int) (new \DateTimeImmutable('1899-12-30'))->diff(new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $m, $d)))->format('%a');
    }

    /** @param list<string> $taken */
    private static function sheetName(string $name, array $taken, int $n): string
    {
        $name = trim((string) preg_replace('/[\[\]:*?\/\\\\]+/u', ' ', $name));
        $name = trim(mb_substr($name, 0, 31));
        if ($name === '' || trim($name, "'") === '') {
            $name = 'Sheet' . $n;
        }
        $base = $name;
        for ($k = 2; in_array(mb_strtolower($name), array_map('mb_strtolower', $taken), true); $k++) {
            $name = mb_substr($base, 0, 31 - strlen((string) $k) - 1) . ' ' . $k;
        }

        return $name;
    }

    private static function esc(string $s): string
    {
        $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s);

        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function xml(string $body): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . $body;
    }

    private static function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }

        return $s;
    }

    private static function contentTypes(int $n): string
    {
        $o = '';
        for ($i = 1; $i <= $n; $i++) {
            $o .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return self::xml('<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $o . '</Types>');
    }

    /** @param list<string> $names */
    private static function workbook(array $names): string
    {
        $o = '';
        foreach ($names as $i => $n) {
            $o .= '<sheet name="' . self::esc($n) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
        }

        return self::xml('<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $o . '</sheets></workbook>');
    }

    private static function workbookRels(int $n): string
    {
        $o = '';
        for ($i = 1; $i <= $n; $i++) {
            $o .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
        }
        $o .= '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        return self::xml('<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $o . '</Relationships>');
    }

    /** Styles by index: 0 text · 1 header · 2 title · 3 amount (#,##0.00) · 4 date · 5 bold text · 6 bold amount · 7 bold date. */
    private static function styles(): string
    {
        return self::xml('<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="dd\-mm\-yyyy"/></numFmts>'
            . '<fonts count="3"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left/><right/><top/><bottom style="thin"><color auto="1"/></bottom><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="8">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1"/>'
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyAlignment="1"><alignment horizontal="right"/></xf>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="4" fontId="1" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'
            . '<xf numFmtId="164" fontId="1" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1" applyAlignment="1"><alignment horizontal="right"/></xf>'
            . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
    }

    /** One cell as XML. $bold: the total row / meta keys. */
    private static function cell(int $col, int $row, string $v, string $lang, bool $bold = false, ?int $forceStyle = null): string
    {
        $ref = self::col($col) . $row;
        if ($forceStyle !== null) {
            return $v === '' ? '' : '<c r="' . $ref . '" s="' . $forceStyle . '" t="inlineStr"><is><t xml:space="preserve">' . self::esc($v) . '</t></is></c>';
        }
        $c = self::classify($v, $lang);
        if ($c[0] === 'n') {
            return '<c r="' . $ref . '" s="' . ($c[2] ? ($bold ? self::S_BMONEY : self::S_MONEY) : ($bold ? self::S_BOLD : self::S_DEFAULT)) . '"><v>' . rtrim(rtrim(sprintf('%.10F', $c[1]), '0'), '.') . '</v></c>';
        }
        if ($c[0] === 'd') {
            return '<c r="' . $ref . '" s="' . ($bold ? self::S_BDATE : self::S_DATE) . '"><v>' . $c[1] . '</v></c>';
        }

        return $c[1] === '' ? '' : '<c r="' . $ref . '" s="' . ($bold ? self::S_BOLD : self::S_DEFAULT) . '" t="inlineStr"><is><t xml:space="preserve">' . self::esc($c[1]) . '</t></is></c>';
    }

    /** @param array{name:string, title?:string, meta?:array<string,string>, labels?:list<string>, rows:list<list<string>>, total?:?list<string>, freeze?:bool} $s */
    private static function sheet(array $s, string $lang): string
    {
        $rows   = [];
        $r      = 0;
        $width  = [];
        $widen  = static function (int $c, string $v) use (&$width): void {
            $width[$c] = max($width[$c] ?? 8, min(60, mb_strlen($v) + 2));
        };
        $line = static function (int $n, string $cells) use (&$rows): void {
            $rows[] = '<row r="' . $n . '">' . $cells . '</row>';
        };
        if (($s['title'] ?? '') !== '') {
            $line(++$r, self::cell(0, $r, (string) $s['title'], $lang, false, self::S_TITLE));
            $line(++$r, '');
        }
        foreach (($s['meta'] ?? []) as $k => $v) {
            if ((string) $v === '') {
                continue;
            }
            $line(++$r, self::cell(0, $r, (string) $k, $lang, false, self::S_BOLD) . self::cell(1, $r, (string) $v, $lang));
            $widen(0, (string) $k);
            $widen(1, (string) $v);
        }
        if (($s['meta'] ?? []) !== []) {
            $line(++$r, '');
        }
        $headRow = 0;
        $labels  = $s['labels'] ?? [];
        if ($labels !== []) {
            $cells = '';
            foreach ($labels as $c => $l) {
                $cells .= self::cell($c, $r + 1, (string) $l, $lang, false, self::S_HEAD);
                $widen($c, (string) $l);
            }
            $line(++$r, $cells);
            $headRow = $r;
        }
        foreach ($s['rows'] as $row) {
            $cells = '';
            foreach (array_values($row) as $c => $v) {
                $cells .= self::cell($c, $r + 1, (string) $v, $lang);
                $widen($c, (string) $v);
            }
            $line(++$r, $cells);
        }
        if (is_array($s['total'] ?? null)) {
            $cells = '';
            foreach (array_values($s['total']) as $c => $v) {
                $cells .= self::cell($c, $r + 1, (string) $v, $lang, true);
                $widen($c, (string) $v);
            }
            $line(++$r, $cells);
        }

        ksort($width);
        $cols = '';
        foreach ($width as $c => $w) {
            $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . $w . '" customWidth="1"/>';
        }
        $view = $headRow > 0 && ($s['freeze'] ?? true)
            ? '<sheetViews><sheetView workbookViewId="0"><pane ySplit="' . $headRow . '" topLeftCell="A' . ($headRow + 1) . '" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            : '<sheetViews><sheetView workbookViewId="0"/></sheetViews>';

        return self::xml('<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>' . $view
            . '<sheetFormatPr defaultRowHeight="15"/>' . ($cols !== '' ? '<cols>' . $cols . '</cols>' : '') . '<sheetData>' . implode('', $rows) . '</sheetData>'
            . '<pageMargins left="0.5" right="0.5" top="0.6" bottom="0.6" header="0.3" footer="0.3"/><pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>');
    }
}
