<?php

declare(strict_types=1);

/**
 * Ledger / saldobalance / balance-sheet / balance-items tests — pure logic over an in-memory SQLite DB:
 *   php -d extension=php_pdo_sqlite bin/ledger-test.php
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Data\BalanceItems;
use App\Data\BalanceSheet;
use App\Data\Ledger;
use App\Data\LoanPack;
use App\Data\Receipts;
use App\Data\EntryAttachments;
use App\Receipts\ReceiptStorage;
use App\Data\LoanReports;
use App\Data\UserSettings;

if (!extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "pdo_sqlite not loaded — re-run with:\n  php -d extension=php_pdo_sqlite bin/ledger-test.php\n");
    exit(2);
}

$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$label}\n"; }
    else     { $fail++; echo "  ✗ {$label}" . ($detail !== '' ? "  ({$detail})" : '') . "\n"; }
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE income (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, status TEXT, doc_number TEXT, customer TEXT, issued_at TEXT, paid_at TEXT,
    amount_ex_vat REAL, vat REAL, total REAL, currency TEXT DEFAULT 'DKK', category TEXT, note TEXT, file_ref TEXT)");
$db->exec("CREATE TABLE receipts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, status TEXT, vendor TEXT, purchased_at TEXT, total REAL, vat REAL, currency TEXT DEFAULT 'DKK',
    category TEXT, note TEXT, file_ref TEXT, paid_privately INT DEFAULT 0, reimbursed_at TEXT)");
$db->exec("CREATE TABLE owner_draws (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, drawn_at TEXT, amount REAL, currency TEXT DEFAULT 'DKK', note TEXT)");
$db->exec("CREATE TABLE cash_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, occurred_at TEXT, direction TEXT, amount REAL, category TEXT, note TEXT)");
$db->exec("CREATE TABLE balance_items (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, kind TEXT, label TEXT, amount REAL, as_of TEXT, note TEXT)");

// 2025: invoice 10000 ex + 2500 moms (paid), invoice 8000 ex + 2000 moms (unpaid); expense 1000 incl. 200 moms (business-paid, with bilag);
// udlæg 500 incl. 100 moms (private, not repaid); draw 3000; moms payment 1000 out. A DRAFT invoice and a foreign-currency one must not show up.
$db->exec("INSERT INTO income (user_id,status,doc_number,customer,issued_at,paid_at,amount_ex_vat,vat,total,category,file_ref) VALUES
    (1,'booked','K-2025-001','Kunde A','2025-02-10','2025-03-01',10000,2500,12500,NULL,'a.pdf'),
    (1,'booked','K-2025-002','Kunde B','2025-11-20',NULL,8000,2000,10000,NULL,NULL),
    (1,'draft','K-2025-003','Kladde','2025-11-21',NULL,100,25,125,NULL,NULL),
    (1,'booked','K-2025-004','Udland','2025-05-01',NULL,100,0,100,NULL,NULL),
    (2,'booked','X','Anden bruger','2025-02-10','2025-03-01',999,0,999,NULL,NULL)");
$db->exec("UPDATE income SET currency='EUR' WHERE doc_number='K-2025-004'");
$db->exec("INSERT INTO receipts (user_id,status,vendor,purchased_at,total,vat,category,file_ref,paid_privately,reimbursed_at) VALUES
    (1,'confirmed','Staples','2025-01-15',1000,200,'Office & Equipment','b.jpg',0,NULL),
    (1,'confirmed','Taxa','2025-06-02',500,100,'Travel & Transport',NULL,1,NULL),
    (1,'draft','Kladde-bon','2025-06-03',50,10,NULL,NULL,0,NULL)");
$db->exec("INSERT INTO owner_draws (user_id,drawn_at,amount,note) VALUES (1,'2025-04-01',3000,'Løn')");
$db->exec("INSERT INTO cash_entries (user_id,occurred_at,direction,amount,category,note) VALUES (1,'2025-05-10','out',1000,'moms','Q1 moms')");

$ledger = new Ledger($db);

echo "1) kassekladde: order, voucher numbers, signs, exclusions\n";
$rows = $ledger->rows(1, '2025-01-01', '2025-12-31');
check('7 booked entries (no draft, no foreign currency, no other user)', count($rows) === 6, (string) count($rows));
check('date order', array_column($rows, 'date') === ['2025-01-15', '2025-02-10', '2025-04-01', '2025-05-10', '2025-06-02', '2025-11-20'], json_encode(array_column($rows, 'date')));
check('voucher numbers run 2025-0001…', $rows[0]['voucher'] === '2025-0001' && $rows[5]['voucher'] === '2025-0006', json_encode(array_column($rows, 'voucher')));
check('income positive, expense negative', $rows[1]['total'] === 12500.0 && $rows[0]['total'] === -1000.0 && $rows[0]['vat'] === -200.0 && $rows[0]['ex'] === -800.0);
check('draw and bank movement are outgoings', $rows[2]['total'] === -3000.0 && $rows[3]['total'] === -1000.0);
check('bilag flag follows file_ref', $rows[1]['receipt'] === true && $rows[5]['receipt'] === false);
check('payment status in Danish', $rows[1]['status'] === 'Betalt 01-03-2025' && $rows[5]['status'] === 'Ikke betalt' && $rows[4]['status'] === 'Udlæg – skyldig til ejer', json_encode(array_column($rows, 'status')));

echo "2) a filtered period keeps the whole year's voucher numbers\n";
$q2 = $ledger->rows(1, '2025-06-01', '2025-12-31');
check('June onwards is two rows', count($q2) === 2);
check('…numbered as in the full year (5 and 6)', $q2[0]['voucher'] === '2025-0005' && $q2[1]['voucher'] === '2025-0006', json_encode(array_column($q2, 'voucher')));

echo "3) Danish export table\n";
$t = $ledger->table(1, '2025-01-01', '2025-12-31');
check('decimal comma, no thousands separator', $t[1]['i_alt'] === '12500,00' && $t[0]['i_alt'] === '-1000,00', json_encode($t[1]));
check('Danish date', $t[1]['dato'] === '10-02-2025');
check('Danish headings', array_keys($t[0]) === ['bilagsnr', 'dato', 'type', 'tekst', 'konto', 'ex_moms', 'moms', 'i_alt', 'bilag', 'status']);
check('text has number · customer', $t[1]['tekst'] === 'K-2025-001 · Kunde A', $t[1]['tekst']);

echo "4) saldobalance\n";
$tb = $ledger->trialBalance(1, '2025-01-01', '2025-12-31');
$bySection = array_count_values(array_column($tb, 'sektion'));
check('sections Indtægter, Udgifter, Privat, Bank', array_keys($bySection) === ['Indtægter', 'Udgifter', 'Privat', 'Bank'], json_encode(array_keys($bySection)));
check('income account sums both invoices', $tb[0]['antal'] === '2' && $tb[0]['i_alt'] === '22500,00' && $tb[0]['moms'] === '4500,00', json_encode($tb[0]));

echo "5) balance items: latest in force, 0 retires\n";
$items = new BalanceItems($db);
$items->set(1, 'asset', 'Udstyr', 9000, '2025-01-01');
$items->set(1, 'asset', 'Udstyr', 7000, '2025-12-31');
$items->set(1, 'liability', 'Lån', 50000, '2025-06-01');
check('before the revaluation: 9000', array_column($items->inForce(1, '2025-06-30'), 'amount', 'label')['Udstyr'] === 9000.0);
check('after: 7000', array_column($items->inForce(1, '2025-12-31'), 'amount', 'label')['Udstyr'] === 7000.0);
check('loan not yet there in March', !isset(array_column($items->inForce(1, '2025-03-01'), 'amount', 'label')['Lån']));
$items->set(1, 'liability', 'Lån', 0, '2025-12-31');
check('amount 0 retires it', !isset(array_column($items->inForce(1, '2025-12-31'), 'amount', 'label')['Lån']));
$items->set(1, 'liability', 'Lån', 50000, '2025-12-31');

echo "6) balance sheet pr. 31-12-2025 (opening bank 2000)\n";
$sheet = new BalanceSheet($db);
$b = $sheet->asOf(1, '2025-12-31', 2000.0, $items->inForce(1, '2025-12-31'));
// bank = 2000 + 12500 received − 1000 expense − 3000 draw − 1000 moms payment = 9500 (udlæg is the owner's money: not business cash out)
// receivables 10000; moms: out 4500 − in 300 − paid 1000 = 3200 owed; udlæg 500; assets 9500+10000+7000=26500; debt 3200+500+50000=53700
$byPost = array_column($b['rows'], 'beloeb', 'post');
check('bank computed', $byPost['Bankindestående'] === '9500,00', json_encode($byPost));
check('receivables = unpaid invoice', $byPost['Tilgodehavender (udestående fakturaer)'] === '10000,00');
check('moms owed', $byPost['Skyldig moms'] === '3200,00');
check('udlæg owed to owner', $byPost['Udlæg skyldig til ejer'] === '500,00');
check('assets total', $b['assets'] === 26500.0, (string) $b['assets']);
check('equity is assets − debt (negative here)', $b['equity'] === -27200.0 && $b['liabilities'] === 53700.0, json_encode([$b['equity'], $b['liabilities']]));
check('passiver = aktiver', $byPost['Passiver i alt'] === $byPost['Aktiver i alt'], json_encode([$byPost['Passiver i alt'], $byPost['Aktiver i alt']]));

echo "7) as-of in the past + a stated bank balance\n";
$b2 = $sheet->asOf(1, '2025-02-28', 0.0, []);
$p2 = array_column($b2['rows'], 'beloeb', 'post');
check('end of Feb: invoice 1 issued and unpaid → receivable 12500', $p2['Tilgodehavender (udestående fakturaer)'] === '12500,00', json_encode($p2));
check('end of Feb: bank negative by the January expense', $p2['Bankindestående'] === '-1000,00');
$items->set(1, 'asset', 'Bank', 12345.67, '2025-12-31');
$b3 = $sheet->asOf(1, '2025-12-31', 2000.0, $items->inForce(1, '2025-12-31'));
$p3 = array_column($b3['rows'], 'beloeb', 'post');
check('stated bank balance overrides the computed one', $p3['Bankindestående'] === '12345,67' && str_starts_with($b3['bank_source'], 'oplyst saldo'), $b3['bank_source']);

echo "8) resultatopgørelse, fakturaoversigt, moms pr. kvartal, budget\n";
$lr = new LoanReports($db);
$pl = array_column($lr->profitLoss(1, '2025-01-01', '2025-12-31', 500.0), 'beloeb', 'post');
check('omsætning = 18000 ex moms', $pl['Omsætning'] === '18000,00', json_encode($pl));
check('udgifter by Danish category, ex moms (800 + 400) + kørsel 500', $pl['Kontor og udstyr'] === '-800,00' && $pl['Rejser og transport'] === '-400,00' && $pl['Udgifter i alt'] === '-1700,00', json_encode($pl));
check('resultat 16300', $pl['Resultat før skat'] === '16300,00');
$inv = $lr->invoices(1, '2025-01-01', '2025-12-31');
check('2 booked DKK invoices, paid + udestående', count($inv) === 2 && $inv[0]['status'] === 'Betalt 01-03-2025' && $inv[1]['status'] === 'Udestående' && $inv[1]['dage_siden_faktura'] !== '', json_encode($inv));
$cu = $lr->customers(1, '2025-01-01', '2025-12-31');
check('per customer: Kunde A 12500 paid, Kunde B 10000 outstanding', $cu[0]['kunde'] === 'Kunde A' && $cu[0]['udestaaende'] === '0,00' && $cu[1]['udestaaende'] === '10000,00', json_encode($cu));
$mq = $lr->momsQuarters(1, 2025);
check('Q1: salgsmoms 2500, købsmoms 200', $mq[0]['salgsmoms'] === '2500,00' && $mq[0]['koebsmoms'] === '200,00' && $mq[0]['til_betaling'] === '2300,00', json_encode($mq[0]));
check('Q2: købsmoms 100 (udlæg) and 1000 paid to SKAT', $mq[1]['koebsmoms'] === '100,00' && $mq[1]['betalt_til_skat'] === '1000,00', json_encode($mq[1]));
check('Q4: salgsmoms 2000; year total 4500', $mq[3]['salgsmoms'] === '2000,00' && $mq[4]['salgsmoms'] === '4500,00', json_encode($mq[4]));
$bu = $lr->budget(1, '2025-12-01', 10.0);
check('budget: 12 months + total, income avg 18000/12 +10%', count($bu['rows']) === 13 && $bu['avg_income'] === 1650.0 && $bu['rows'][0]['maaned'] === 'januar 2026', json_encode([$bu['avg_income'], $bu['rows'][0]]));
$bo = $lr->budget(1, '2025-12-01', 0.0, 20000.0, 5000.0);
check('budget overrides', $bo['rows'][12]['resultat'] === '180000,00', json_encode($bo['rows'][12]));

echo "9) the pack as one document\n";
$t1 = App\Support\DataExport::shape(App\Support\DataExport::table(['rows' => $mq]), [], 'da');
$page = App\Support\DataExport::html('Regnskabspakke', ['sections' => [['title' => 'A', 'table' => $t1], ['title' => 'B', 'table' => $t1]]], ['Periode' => '2025'], '', 'da');
check('two titled sections, second starts a new page', substr_count($page, '<h2') === 2 && substr_count($page, 'class="pb"') === 1);
check('Danish headings in the section', str_contains($page, 'Købsmoms') && str_contains($page, 'Betalt til SKAT'));
check('thousands separators on the page only', App\Support\DataExport::thousands('1234567,89') === '1.234.567,89' && App\Support\DataExport::thousands('-3456,00') === '-3.456,00' && App\Support\DataExport::thousands('007') === '007' && App\Support\DataExport::thousands('12,5') === '12,5');
$wide = App\Support\DataExport::html('X', ['sections' => [['title' => 'L', 'table' => ['columns' => ['bilagsnr', 'dato', 'type', 'tekst', 'konto', 'ex_moms', 'moms', 'i_alt', 'bilag', 'status'], 'labels' => ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j'],
    'rows' => [['2026-001', '02-03-2026', 'Udgift', 'En ret lang tekst om en leverandør og noget andet', 'Kontor', '1234,50', '308,60', '1543,10', 'Ja', 'Betalt'], ['I alt', '', '', '', '', '1234,50', '308,60', '1543,10', '', '']], 'total' => null]]]], [], '', 'da');
check('wide table: small type, amounts right-aligned with separators, text column takes the room, sum row bold', str_contains($wide, 'class="wide"') && str_contains($wide, '<td class="n">1.234,50</td>') && str_contains($wide, 'class="t"') && str_contains($wide, '<tr class="sum">'));

echo "10) LoanPack builds the card from the pieces\n";
$db->exec("CREATE TABLE user_settings (user_id INT, setting_key TEXT, setting_value TEXT, PRIMARY KEY (user_id, setting_key))");
$db->exec("INSERT INTO user_settings VALUES (1, 'cash_opening', '2000')");
$lp   = new LoanPack($ledger, $lr, $sheet, $items, new UserSettings($db), static fn (int $u, ?string $f, ?string $t): float => $t !== null && $t >= '2025-01-01' ? 500.0 : 0.0);   // 500 of driving in 2025, none before
$card = $lp->card(1, 2025);
check('card kind and year', $card['kind'] === 'loan_pack' && $card['year'] === 2025);
check('eight tabs, in order (no budget in the pack)', array_column($card['sections'], 'id') === ['result', 'balance', 'equity', 'moms', 'customers', 'invoices', 'trial', 'ledger'], json_encode(array_column($card['sections'], 'id')));
check('key figures', $card['key']['omsaetning'] === '18000,00' && $card['key']['resultat'] === '16300,00' && $card['key']['udestaaende'] === '10000,00', json_encode($card['key']));
check('download links (PDF and Excel only) carry the year', str_contains($card['pdf_url'], 'format=pdf') && str_contains($card['xlsx_url'], 'format=xlsx') && str_contains(urldecode($card['xlsx_url']), '"year":2025') && !isset($card['csv_url']) && !isset($card['zip_url']));
$byId = array_column($card['sections'], null, 'id');
check('every amount says ex or incl. moms: result ex, balance incl., customers incl., invoices/trial/ledger have separate ex / moms / incl. columns',
    str_contains($byId['result']['title'], 'ekskl. moms') && in_array('Beløb ekskl. moms', $byId['result']['labels'], true)
    && str_contains($byId['balance']['title'], 'inkl. moms') && in_array('Beløb inkl. moms', $byId['balance']['labels'], true)
    && str_contains($byId['customers']['title'], 'inkl. moms') && in_array('Faktureret inkl. moms', $byId['customers']['labels'], true) && in_array('Udestående inkl. moms', $byId['customers']['labels'], true)
    && in_array('Beløb ekskl. moms', $byId['invoices']['labels'], true) && in_array('Beløb inkl. moms', $byId['invoices']['labels'], true) && in_array('Moms', $byId['invoices']['labels'], true)
    && in_array('Beløb ekskl. moms', $byId['ledger']['labels'], true), json_encode(array_map(static fn (array $x): array => [$x['title'], $x['labels']], $card['sections'])));
$eq = array_column($byId['equity']['rows'], 1, 0);
check('equity statement: opening + result − draws ± … = the balance\'s equity, difference 0,00 (the unpaid driving deduction is a debt to the owner, so it nets out)', ($eq['Difference'] ?? '') === '0,00' && ($eq['Egenkapital i balancen'] ?? 'x') === ($eq['Beregnet egenkapital pr. ' . \App\Support\Kr::date(min('2025-12-31', date('Y-m-d')))] ?? 'y')
    && ($eq['Årets resultat før skat'] ?? '') === '16300,00' && !isset($eq['+ Kørselsfradrag (ikke kontant)']) && ($eq['− Private hævninger'] ?? '') === '-3000,00', json_encode($eq));
$debt = array_column($byId['balance']['rows'], 2, 1);
check('the balance shows the undrawn kørepenge (500,00) as a debt to the owner', ($debt['Kørepenge skyldig til ejer'] ?? '') === '500,00', json_encode($debt));
check('balance items in force are listed', count($card['items']) >= 1);
check('export build has eight sections', count($lp->build(1, 2025)['sections']) === 8);

echo "10b) kørepenge drawn: pays off the debt to the owner, equity unchanged\n";
$eqBefore = $sheet->asOf(1, '2025-12-31', 2000.0, [], 500.0)['equity'];   // no hand-entered items, so the bank is the computed one
$db->exec("ALTER TABLE owner_draws ADD COLUMN kind TEXT"); $db->exec("ALTER TABLE owner_draws ADD COLUMN period_from TEXT"); $db->exec("ALTER TABLE owner_draws ADD COLUMN period_to TEXT");
$db->exec("INSERT INTO owner_draws (user_id, drawn_at, amount, currency, note, kind, period_from, period_to) VALUES (1, '2025-11-01', 200, 'DKK', 'Kørepenge', 'mileage', '2025-01-01', '2025-06-30')");
$p2   = $lp->build(1, 2025);
$rows2 = array_column(array_column($p2['sections'], null, 'id')['balance']['rows'], 'beloeb', 'post');
$eq2  = array_column(array_column($p2['sections'], null, 'id')['equity']['rows'], 'beloeb', 'post');
check('debt to the owner is now 300,00 (500 driving − 200 drawn)', ($rows2['Kørepenge skyldig til ejer'] ?? '') === '300,00', json_encode($rows2));
$eqAfter = $sheet->asOf(1, '2025-12-31', 2000.0, [], 500.0)['equity'];
check('equity is unchanged by a kørepenge drawing (bank −200, debt −200)', abs($eqAfter - $eqBefore) < 0.005, $eqBefore . ' vs ' . $eqAfter);
check('and the statement still goes up (kørepenge are not in the drawings line)', ($eq2['Difference'] ?? '') === '0,00' && ($eq2['− Private hævninger'] ?? '') === '-3000,00', json_encode($eq2));

echo "11) udlæg list: owed first, then repaid; per currency; tags on expense rows\n";
$db->exec("INSERT INTO receipts (user_id,status,vendor,purchased_at,total,vat,currency,paid_privately,reimbursed_at) VALUES
    (1,'confirmed','Amazon','2025-03-03',50,0,'EUR',1,NULL),
    (1,'confirmed','Elgiganten','2025-04-04',700,140,'DKK',1,'2025-05-05'),
    (1,'draft','Kladde udlæg','2025-04-05',9,1,'DKK',1,NULL)");
$rc = new Receipts($db);
$ul = $rc->udlaegList(1);
check('udlæg rows: the earlier private Taxa + Amazon (owed) + Elgiganten (repaid); drafts excluded', count($ul['items']) === 3, json_encode(array_column($ul['items'], 'vendor')));
check('owed first', $ul['items'][0]['status'] === 'owed' && $ul['items'][2]['status'] === 'reimbursed', json_encode(array_column($ul['items'], 'status')));
$owed = array_column($ul['owed'], 'total', 'currency');
check('owed per currency, never blended: DKK 500 (Taxa), EUR 50', $owed === ['DKK' => 500.0, 'EUR' => 50.0] || $owed === ['EUR' => 50.0, 'DKK' => 500.0], json_encode($ul['owed']));
check('repaid DKK 700', array_column($ul['repaid'], 'total', 'currency') === ['DKK' => 700.0], json_encode($ul['repaid']));
$tags = array_column($rc->summary(1, '2025-01-01', '2025-12-31')['items'], 'udlaeg', 'vendor');
check('expense rows carry the tag', $tags['Taxa'] === 'owed' && $tags['Elgiganten'] === 'reimbursed' && $tags['Staples'] === '', json_encode($tags));
$rc->unreimburse(1, (int) $db->query("SELECT id FROM receipts WHERE vendor='Elgiganten'")->fetchColumn());
check('undo makes it owed again', count($rc->udlaegList(1)['owed']) === 2 && array_column($rc->udlaegList(1)['owed'], 'total', 'currency')['DKK'] === 1200.0);

echo "12) expenses card: paid-privately filter\n";
$ac = $rc->expensesCard(1, null, null, 'All time', null, 'any');
$ow = $rc->expensesCard(1, null, null, 'All time', null, 'owed');
$rp = $rc->expensesCard(1, null, null, 'All time', null, 'repaid');
$plain = $rc->expensesCard(1, null, null, 'All time');
check('any = owed + repaid private ones only', count(array_filter($ac['items'], static fn (array $i): bool => $i['udlaeg'] === '')) === 0 && $ac['count'] >= 3, json_encode(array_column($ac['items'], 'udlaeg')));
check('owed excludes repaid, repaid excludes owed', count(array_filter($ow['items'], static fn (array $i): bool => $i['udlaeg'] !== 'owed')) === 0 && count(array_filter($rp['items'], static fn (array $i): bool => $i['udlaeg'] !== 'reimbursed')) === 0);
check('unfiltered card has every confirmed expense, rows tagged', $plain['count'] > $ac['count'] && $plain['paid_privately'] === '' && $plain['kind'] === 'expenses');
check('currencies stay separate in the filtered totals', in_array('EUR', array_column($ac['currencies'], 'currency'), true) && in_array('DKK', array_column($ac['currencies'], 'currency'), true), json_encode($ac['currencies']));

echo "13) extra attachments on an entry\n";
$db->exec("CREATE TABLE entry_attachments (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, entity_type TEXT, entity_id INT, file_ref TEXT, mime TEXT, name TEXT, size INT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$tmpDir = sys_get_temp_dir() . '/kachow-att-' . bin2hex(random_bytes(4));
$store  = new ReceiptStorage($tmpDir);
$src    = tempnam(sys_get_temp_dir(), 'src'); file_put_contents($src, "%PDF-1.4 test");
$stored = $store->storeFile(1, $src, filesize($src), 'Timeseddel DSB 30.09-30.10.pdf');
check('a PDF is stored verbatim under a random name', preg_match('/^[0-9a-f]{32}\.pdf$/', $stored['file_ref']) === 1 && $stored['mime'] === 'application/pdf' && is_file($tmpDir . '/1/' . $stored['file_ref']));
check('display name keeps the readable name', $stored['name'] === 'Timeseddel DSB 30.09-30.10.pdf', $stored['name']);
$bad = false; try { $store->storeFile(1, $src, filesize($src), 'evil.php'); } catch (RuntimeException $e) { $bad = true; }
check('a .php (or any unlisted type) is refused', $bad);
$big = false; try { $store->storeFile(1, $src, 13 * 1024 * 1024, 'x.pdf'); } catch (RuntimeException $e) { $big = true; }
check('over 12 MB is refused', $big);
$ea = new EntryAttachments($db);
$aid = $ea->add(1, 'income', 7, $stored['file_ref'], $stored['mime'], $stored['name'], $stored['size']);
$ea->add(1, 'income', 8, 'other.pdf', 'application/pdf', 'other.pdf', 10);
check('listed for its own entry only', count($ea->listFor(1, 'income', 7)) === 1 && count($ea->listFor(1, 'expense', 7)) === 0 && count($ea->listFor(1, 'income', 8)) === 1);
check('another user cannot read it', $ea->get(2, $aid) === null && $ea->get(1, $aid)['name'] === $stored['name']);
$ea->purgeFor(1, 'income', 7, $store);
check('purging the entry removes rows and files', $ea->listFor(1, 'income', 7) === [] && !is_file($tmpDir . '/1/' . $stored['file_ref']) && count($ea->listFor(1, 'income', 8)) === 1);
$ref = $ea->delete(1, (int) $db->query("SELECT id FROM entry_attachments WHERE entity_id = 8")->fetchColumn());
check('delete returns the file ref and drops the row', $ref === 'other.pdf' && $ea->listFor(1, 'income', 8) === []);
$rows = $ledger->rows(1, '2025-01-01', '2025-12-31');
check('ledger rows know their entry (for the bilag zip)', $rows[1]['entity'] === 'income' && $rows[1]['entity_id'] > 0 && $rows[0]['entity'] === 'expense');
@unlink($src); @array_map('unlink', glob($tmpDir . '/1/*') ?: []); @rmdir($tmpDir . '/1'); @rmdir($tmpDir);

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail > 0 ? 1 : 0);
