<?php

declare(strict_types=1);

/** The Excel writer (Support/Xlsx) and the xlsx format of ExportPage: valid package, real numbers and dates, safe text, the cover sheet of a statement pack. */
require __DIR__ . '/../vendor/autoload.php';

use App\Support\ExportPage;
use App\Support\Xlsx;

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ✓ ' : '  ✗ ') . $l . ($ok || $d === '' ? '' : '  — ' . $d) . "\n"; }

echo "1) cell classification\n";
$c = static fn (string $v, string $l = 'da'): array => Xlsx::classify($v, $l);
check('1234,56 is the number 1234.56 with decimals', $c('1234,56') === ['n', 1234.56, true], json_encode($c('1234,56')));
check('Danish thousands dot: 1.234,50', $c('1.234,50') === ['n', 1234.5, true], json_encode($c('1.234,50')));
check('-18000,00 negative', $c('-18000,00')[1] === -18000.0);
check('whole number has no decimal format', $c('12') === ['n', 12.0, false]);
check('English: 1,234.5', $c('1,234.5', 'en') === ['n', 1234.5, true], json_encode($c('1,234.5', 'en')));
check('dates in three spellings give the same serial (2026-03-09 = 46090)', $c('09-03-2026') === ['d', 46090] && $c('09.03.2026') === ['d', 46090] && $c('2026-03-09') === ['d', 46090], json_encode([$c('09-03-2026'), $c('2026-03-09')]));
check('an impossible date stays text', $c('31-02-2026')[0] === 's');
check('007, K-2026-001, a 16-digit id and plain words stay text', $c('007')[0] === 's' && $c('K-2026-001')[0] === 's' && $c('1234567890123456')[0] === 's' && $c('Husleje')[0] === 's');
check('"=SUM(A1)" stays text', $c('=SUM(A1)')[0] === 's');

echo "2) the workbook\n";
$bytes = Xlsx::build([
    ['name' => 'Resultat 2026', 'title' => 'Resultatopgørelse 2026', 'meta' => ['Periode' => '2026'], 'labels' => ['Post', 'Beløb', 'Dato'], 'rows' => [['Omsætning', '18000,00', '09-03-2026'], ['=1+1', '0,50', '']], 'total' => ['I alt', '18000,50', '']],
    ['name' => 'Resultat 2026', 'labels' => ['A'], 'rows' => [['<b>&"x"</b>']]],
    ['name' => 'a/b:c*d?[e]', 'rows' => []],
], 'da');
$tmp = tempnam(sys_get_temp_dir(), 'xt'); file_put_contents($tmp, $bytes);
$zip = new ZipArchive();
check('it is a zip', $zip->open($tmp) === true);
$need = ['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml', 'xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml', 'xl/worksheets/sheet3.xml'];
check('all parts are there', array_filter($need, static fn (string $n): bool => $zip->locateName($n) === false) === []);
$bad = [];
foreach ($need as $n) {
    libxml_use_internal_errors(true);
    if (simplexml_load_string((string) $zip->getFromName($n)) === false) {
        $bad[] = $n;
    }
}
check('every part is well-formed XML', $bad === [], implode(',', $bad));
$wb = (string) $zip->getFromName('xl/workbook.xml');
check('sheet names: unique and cleaned of / : * ? [ ]', str_contains($wb, 'name="Resultat 2026"') && str_contains($wb, 'name="Resultat 2026 2"') && str_contains($wb, 'name="a b c d e"'), $wb);
$s1 = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
check('the amount is a numeric cell with the amount style, not text', str_contains($s1, '<c r="B5" s="3"><v>18000</v></c>') || preg_match('/<c r="B\d+" s="3"><v>18000<\/v><\/c>/', $s1) === 1, $s1);
check('the date is a serial with the date style', preg_match('/<c r="C\d+" s="4"><v>46090<\/v><\/c>/', $s1) === 1);
check('a text that looks like a formula is an inline string', str_contains($s1, 't="inlineStr"><is><t xml:space="preserve">=1+1</t>'));
check('the header row is frozen', str_contains($s1, 'state="frozen"') && str_contains($s1, 'ySplit="5"'), substr($s1, 0, 400));
check('the total row is bold', preg_match('/<c r="B\d+" s="6"><v>18000.5<\/v><\/c>/', $s1) === 1);
check('markup in a cell is escaped', str_contains((string) $zip->getFromName('xl/worksheets/sheet2.xml'), '&lt;b&gt;&amp;&quot;x&quot;&lt;/b&gt;'));
$zip->close();
@unlink($tmp);

echo "3) a statement pack through ExportPage\n";
$built = [
    'sections' => [
        ['title' => 'Resultatopgørelse 2026', 'table' => ['columns' => ['post', 'beloeb'], 'labels' => ['Post', 'Beløb'], 'rows' => [['Omsætning', '18000,00'], ['Resultat før skat', '16300,00']], 'total' => null]],
        ['title' => 'Kassekladde 2026', 'table' => ['columns' => ['dato', 'tekst'], 'labels' => ['Dato', 'Tekst'], 'rows' => [['2026-01-05', 'Faktura K-2026-001']], 'total' => null]],
    ],
    'key' => ['Omsætning' => '18000,00', 'Resultat før skat' => '16300,00'], 'meta' => ['Periode' => '2026'],
];
$f = ExportPage::render($built, ['source' => 'get_loan_pack', 'title' => 'Regnskabspakke 2026', 'lang' => 'da'], 'xlsx', 'Alex Example');
check('mime and file name', $f['mime'] === ExportPage::XLSX && str_ends_with($f['filename'], '.xlsx') && str_starts_with($f['filename'], 'get_loan_pack_'), $f['filename']);
$tmp = tempnam(sys_get_temp_dir(), 'xt'); file_put_contents($tmp, $f['body']);
$zip = new ZipArchive(); $zip->open($tmp);
$wb = (string) $zip->getFromName('xl/workbook.xml');
check('a cover sheet first, then one sheet per section', preg_match_all('/<sheet /', $wb) === 3 && strpos($wb, 'Forside') < strpos($wb, 'Resultatopgørelse 2026') && str_contains($wb, 'Kassekladde 2026'), $wb);
$cover = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
check('the cover has title, period, who made it, key figures as numbers and the contents', str_contains($cover, 'Regnskabspakke 2026') && str_contains($cover, 'Periode') && str_contains($cover, 'Alex Example') && str_contains($cover, 'Resultat før skat')
    && preg_match('/<v>16300<\/v>/', $cover) === 1 && str_contains($cover, 'Kassekladde 2026'));
$zip->close(); @unlink($tmp);
$one = ExportPage::render(['columns' => ['a', 'b'], 'labels' => ['Navn', 'Antal'], 'rows' => [['x', '3']], 'total' => ['I alt', '3']], ['source' => 'get_expenses', 'lang' => 'da'], 'xlsx');
check('a plain table gives a one-sheet workbook', str_starts_with($one['body'], 'PK') && str_ends_with($one['filename'], '.xlsx'));

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail > 0 ? 1 : 0);
