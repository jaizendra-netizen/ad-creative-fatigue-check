<?php
declare(strict_types=1);
require __DIR__ . '/../src/AdCreativeFatigueCheck.php';
use OneGTMLab\AdCreativeFatigueCheck\AdCreativeFatigueCheck as C;

$fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fail++; } }
function parseError(string $csv): string { try { C::parseCsv($csv); } catch (InvalidArgumentException $e) { return $e->getMessage(); } return ''; }
$H = "creative,week,impressions,clicks\n";

// CTR formatting: 17 / 1000 = 1.70%, 0 impressions = n/a.
check('CTR 2 decimals', C::ctr(100.0 * 17 / 1000) === '1.70%');
check('CTR n/a', C::ctr(null) === 'n/a');

// Hand-checked: weeks 2.00%, 2.20%, 1.70%, 1.40%, 1.20% at 1000 impressions each.
//  week 3: earlier average (2.00 + 2.20) / 2 = 2.10, drop (2.10 - 1.70) / 2.10 = 19.05% -> not flagged at 20
//  week 4: earlier average (2.00 + 2.20 + 1.70) / 3 = 1.9667, drop 28.8% -> flagged
//  week 5: earlier average (2.00 + 2.20 + 1.70 + 1.40) / 4 = 1.825, drop 34.2% -> flagged
$csv = $H . "A,2026-03-16,1000,17\nA,2026-03-02,1000,20\nA,2026-03-09,1000,22\nA,2026-03-23,1000,14\nA,2026-03-30,1000,12\n";
$res = C::analyze(C::parseCsv($csv), 20.0);
$a = $res['creatives'][0];
check('rows are sorted by week before use', $a['flags'][0]['week'] === '2026-03-23');
check('two flagged weeks', count($a['flags']) === 2 && $a['flags'][1]['week'] === '2026-03-30');
check('week 3 at 19.05% is not flagged at --drop 20', !in_array('2026-03-16', array_column($a['flags'], 'week'), true));
check('week 3 is flagged at --drop 19', in_array('2026-03-16', array_column(C::analyze(C::parseCsv($csv), 19.0)['creatives'][0]['flags'], 'week'), true));
check('drop of week 4 is 28.8%', sprintf('%.1f', $a['flags'][0]['drop']) === '28.8');
check('drop of week 5 is 34.2%', sprintf('%.1f', $a['flags'][1]['drop']) === '34.2');
check('totals: 5000 impressions, 85 clicks, overall 1.70%', $a['impressions'] === 5000 && $a['clicks'] === 85 && C::ctr($a['overall_ctr']) === '1.70%');
check('first 2.00% and last 1.20%', C::ctr($a['first_ctr']) === '2.00%' && C::ctr($a['last_ctr']) === '1.20%');

// A drop of exactly the threshold is not "more than": 2.00% then 1.60% is exactly 20%.
$edge = C::analyze(C::parseCsv($H . "E,2026-01-05,1000,20\nE,2026-01-12,1000,16\n"), 20.0);
check('exactly 20% down is not flagged', count($edge['creatives'][0]['flags']) === 0);
$edge = C::analyze(C::parseCsv($H . "E,2026-01-05,1000,20\nE,2026-01-12,1000,15\n"), 20.0);
check('25% down is flagged', count($edge['creatives'][0]['flags']) === 1);
check('a rise is never flagged', count(C::analyze(C::parseCsv($H . "E,2026-01-05,1000,10\nE,2026-01-12,1000,40\n"), 0.0)['creatives'][0]['flags']) === 0);

// Zero-impression weeks have no CTR, are not flagged and do not enter the earlier average.
$z = C::analyze(C::parseCsv($H . "Z,2026-03-02,500,10\nZ,2026-03-09,0,0\nZ,2026-03-16,500,5\n"), 20.0)['creatives'][0];
check('zero-impression week skipped in the average: earlier average is 2.00%', count($z['flags']) === 1 && C::ctr($z['flags'][0]['earlier_avg']) === '2.00%' && sprintf('%.1f', $z['flags'][0]['drop']) === '50.0');
check('creative whose first week has no impressions: first CTR n/a', C::ctr(C::analyze(C::parseCsv($H . "Q,2026-03-02,0,0\nQ,2026-03-09,100,5\n"))['creatives'][0]['first_ctr']) === 'n/a');
check('a week needs an earlier week with impressions: none flagged', count(C::analyze(C::parseCsv($H . "Q,2026-03-02,0,0\nQ,2026-03-09,100,1\n"))['creatives'][0]['flags']) === 0);

// The sample file, hand-checked (see the comments above for Ad A).
//  Ad B: 1.50%, 1.55%, 1.45%: week 3 earlier average 1.525, down 4.9% -> not flagged; totals 6000 impressions, 90 clicks, 1.50%
//  Ad C: 2.00%, n/a, 1.00%: week 3 down 50.0% -> flagged; totals 1000 impressions, 15 clicks, 1.50%
$res = C::analyze(C::parseCsv((string) file_get_contents(__DIR__ . '/../sample.csv')), 20.0);
check('sample: 3 creatives in name order', array_column($res['creatives'], 'creative') === ['Ad A', 'Ad B', 'Ad C']);
check('sample: Ad B has 6000 impressions, 90 clicks, 1.50%, no flags', $res['creatives'][1]['impressions'] === 6000 && $res['creatives'][1]['clicks'] === 90 && C::ctr($res['creatives'][1]['overall_ctr']) === '1.50%' && !$res['creatives'][1]['flags']);
check('sample: Ad C has 1000 impressions, 15 clicks, 1.50%, flagged 2026-03-16', $res['creatives'][2]['impressions'] === 1000 && $res['creatives'][2]['clicks'] === 15 && $res['creatives'][2]['flags'][0]['week'] === '2026-03-16');
check('sample: summary lists Ad A and Ad C', $res['flagged_creatives'] === ['Ad A', 'Ad C']);
check('render ends with the summary line', str_ends_with(C::render($res), "creatives with at least one flagged week: 2 of 3 (Ad A, Ad C)\n"));

// Errors name the row.
check('clicks above impressions names the row', parseError($H . "A,2026-03-02,10,1\nB,2026-03-02,10,11\n") === 'row 2 (creative B): clicks (11) are more than impressions (10)');
check('bad date names the row', parseError($H . "A,2026-13-40,10,1\n") === "row 1 (creative A): bad week '2026-13-40', use yyyy-mm-dd");
check('bad date text', str_contains(parseError($H . "A,last week,10,1\n"), "bad week 'last week'"));
check('bad impressions', str_contains(parseError($H . "A,2026-03-02,ten,1\n"), "row 1 (creative A): bad impressions 'ten'"));
check('negative clicks', str_contains(parseError($H . "A,2026-03-02,10,-1\n"), "bad clicks '-1'"));
check('decimal clicks', str_contains(parseError($H . "A,2026-03-02,10,1.5\n"), "bad clicks '1.5'"));
check('empty creative', str_contains(parseError($H . ",2026-03-02,10,1\n"), 'creative is empty'));
check('duplicate week for one creative', str_contains(parseError($H . "A,2026-03-02,10,1\nA,2026-03-02,10,1\n"), 'row 2 (creative A): week 2026-03-02 appears twice for this creative (first at row 1)'));
check('same week on two creatives is fine', parseError($H . "A,2026-03-02,10,1\nB,2026-03-02,10,1\n") === '');
check('missing columns listed', parseError("creative,week\nA,2026-03-02\n") === 'missing column(s): impressions, clicks');
check('wrong cell count', str_contains(parseError($H . "A,2026-03-02,10\n"), 'row 1: expected 4 cells, found 3'));
check('empty file', parseError('') === 'the file is empty');
check('header only', parseError($H) === 'the file has a header but no rows');
check('header order, case and BOM are free', count(C::parseCsv("\xEF\xBB\xBFClicks,Impressions,Week,Creative\n1,10,2026-03-02,A\n")) === 1);

// --drop values.
check('drop 20 ok', C::parseDrop('20') === 20.0 && C::parseDrop('12.5') === 12.5 && C::parseDrop('0') === 0.0 && C::parseDrop('100') === 100.0);
foreach (['-5', 'abc', '101', '', '1e1', '20%'] as $bad) {
    $msg = '';
    try { C::parseDrop($bad); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
    check("bad --drop '$bad' rejected", $msg === "bad --drop '$bad', use a number from 0 to 100");
}

// CLI.
$bin = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/ad-creative-fatigue-check');
$sample = escapeshellarg(__DIR__ . '/../sample.csv');
exec($bin . ' ' . $sample . ' --drop 20 2>&1', $out, $code);
check('CLI exits 0 on the sample', $code === 0 && $out[0] === 'creatives: 3, drop threshold: 20% (set by you)' && str_starts_with($out[1], 'Ad A: weeks 5, impressions 5000, clicks 85, overall CTR 1.70%'));
exec($bin . ' --drop=19 ' . $sample . ' 2>&1', $outB, $codeB);
check('CLI accepts --drop=19 before the file and flags Ad A week 3', $codeB === 0 && str_contains(implode("\n", $outB), 'flagged 2026-03-16'));
exec($bin . ' ' . $sample . ' --drop abc 2>&1', $out2, $code2);
check('CLI exits 1 on a bad --drop with a clear message', $code2 === 1 && $out2 === ["error: bad --drop 'abc', use a number from 0 to 100"]);
$tmp = tempnam(sys_get_temp_dir(), 'acf');
file_put_contents($tmp, $H . "A,2026-03-02,5,9\n");
exec($bin . ' ' . escapeshellarg($tmp) . ' 2>&1', $out3, $code3);
check('CLI exits 1 when clicks exceed impressions', $code3 === 1 && $out3 === ['error: row 1 (creative A): clicks (9) are more than impressions (5)']);
unlink($tmp);
exec($bin . ' /no/such/file.csv 2>&1', $out4, $code4);
check('CLI exits 2 on a missing file', $code4 === 2 && $out4 === ['error: cannot read /no/such/file.csv']);
exec($bin . ' 2>&1', $out5, $code5);
check('CLI exits 2 with usage when no file is given', $code5 === 2 && str_starts_with($out5[0], 'usage:'));
exec($bin . ' ' . $sample . ' --bogus 2>&1', $out6, $code6);
check('CLI exits 2 on an unknown option', $code6 === 2 && $out6 === ['error: unknown option --bogus']);
exit($fail ? 1 : 0);
