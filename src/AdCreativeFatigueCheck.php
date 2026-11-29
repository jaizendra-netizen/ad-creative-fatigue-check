<?php
declare(strict_types=1);

namespace OneGTMLab\AdCreativeFatigueCheck;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Flags weeks where an ad creative's click-through rate fell below its own earlier average.
 *
 * Input rows: creative, week (yyyy-mm-dd, any day of that week), impressions, clicks.
 * CTR % = clicks / impressions * 100. A week is flagged when its CTR is lower than the
 * simple average of the weekly CTRs of all earlier weeks of the same creative by more than
 * $drop percent (relative). Weeks with 0 impressions have no CTR and are skipped.
 * The drop threshold is a setting you choose; the tool does not know a "right" value.
 */
final class AdCreativeFatigueCheck
{
    public const COLUMNS = ['creative', 'week', 'impressions', 'clicks'];
    public const DEFAULT_DROP = 20.0;

    /**
     * @return list<array{row:int,creative:string,week:string,impressions:int,clicks:int}>
     */
    public static function parseCsv(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $fh = fopen('php://memory', 'r+');
        fwrite($fh, $text);
        rewind($fh);

        $header = null;
        $rows = [];
        $seen = [];
        $n = 0;
        while (($cells = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if ($cells === [null] || self::allBlank($cells)) {
                continue;
            }
            $cells = array_map(static fn($c) => trim((string) $c), $cells);
            if ($header === null) {
                $header = array_map('strtolower', $cells);
                $missing = array_values(array_diff(self::COLUMNS, $header));
                if ($missing) {
                    fclose($fh);
                    throw new InvalidArgumentException('missing column(s): ' . implode(', ', $missing));
                }
                continue;
            }
            $n++;
            try {
                if (count($cells) !== count($header)) {
                    throw new InvalidArgumentException('expected ' . count($header) . ' cells, found ' . count($cells));
                }
                $r = array_combine($header, $cells);
                if ($r['creative'] === '') {
                    throw new InvalidArgumentException('creative is empty');
                }
                if (!self::validDate($r['week'])) {
                    throw new InvalidArgumentException("bad week '" . $r['week'] . "', use yyyy-mm-dd");
                }
                foreach (['impressions', 'clicks'] as $f) {
                    if (!preg_match('/^\d{1,15}$/', $r[$f])) {
                        throw new InvalidArgumentException("bad $f '" . $r[$f] . "', use a whole number of 0 or more");
                    }
                }
                $imp = (int) $r['impressions'];
                $clk = (int) $r['clicks'];
                if ($clk > $imp) {
                    throw new InvalidArgumentException("clicks ($clk) are more than impressions ($imp)");
                }
                $key = $r['creative'] . "\x00" . $r['week'];
                if (isset($seen[$key])) {
                    throw new InvalidArgumentException("week " . $r['week'] . ' appears twice for this creative (first at row ' . $seen[$key] . ')');
                }
                $seen[$key] = $n;
            } catch (InvalidArgumentException $e) {
                fclose($fh);
                $who = isset($r['creative']) && $r['creative'] !== '' ? ' (creative ' . $r['creative'] . ')' : '';
                throw new InvalidArgumentException("row $n$who: " . $e->getMessage());
            }
            $rows[] = ['row' => $n, 'creative' => $r['creative'], 'week' => $r['week'], 'impressions' => $imp, 'clicks' => $clk];
        }
        fclose($fh);
        if ($header === null) {
            throw new InvalidArgumentException('the file is empty');
        }
        if (!$rows) {
            throw new InvalidArgumentException('the file has a header but no rows');
        }
        return $rows;
    }

    /** Parses a --drop value: a plain number from 0 to 100. */
    public static function parseDrop(string $v): float
    {
        if (!preg_match('/^\d+(\.\d+)?$/', $v) || (float) $v > 100.0) {
            throw new InvalidArgumentException("bad --drop '$v', use a number from 0 to 100");
        }
        return (float) $v;
    }

    /**
     * @param list<array{row:int,creative:string,week:string,impressions:int,clicks:int}> $rows
     * @return array{drop:float,creatives:list<array<string,mixed>>,flagged_creatives:list<string>}
     */
    public static function analyze(array $rows, float $drop = self::DEFAULT_DROP): array
    {
        $by = [];
        foreach ($rows as $r) {
            $by[$r['creative']][] = $r;
        }
        ksort($by, SORT_STRING);

        $creatives = [];
        $flaggedNames = [];
        foreach ($by as $name => $weeks) {
            $name = (string) $name;
            usort($weeks, static fn($a, $b) => strcmp($a['week'], $b['week']));
            $imp = 0;
            $clk = 0;
            $sumEarlier = 0.0;
            $countEarlier = 0;
            $flags = [];
            foreach ($weeks as $w) {
                $imp += $w['impressions'];
                $clk += $w['clicks'];
                if ($w['impressions'] === 0) {
                    continue;
                }
                $ctr = 100.0 * $w['clicks'] / $w['impressions'];
                if ($countEarlier > 0) {
                    $avg = $sumEarlier / $countEarlier;
                    if ($avg > 0.0) {
                        $relDrop = 100.0 * ($avg - $ctr) / $avg;
                        if ($relDrop > $drop + 1e-9) {
                            $flags[] = ['week' => $w['week'], 'ctr' => $ctr, 'earlier_avg' => $avg, 'drop' => $relDrop];
                        }
                    }
                }
                $sumEarlier += $ctr;
                $countEarlier++;
            }
            $first = $weeks[0];
            $last = $weeks[count($weeks) - 1];
            $creatives[] = [
                'creative' => $name,
                'weeks' => count($weeks),
                'impressions' => $imp,
                'clicks' => $clk,
                'overall_ctr' => $imp > 0 ? 100.0 * $clk / $imp : null,
                'first_ctr' => $first['impressions'] > 0 ? 100.0 * $first['clicks'] / $first['impressions'] : null,
                'last_ctr' => $last['impressions'] > 0 ? 100.0 * $last['clicks'] / $last['impressions'] : null,
                'flags' => $flags,
            ];
            if ($flags) {
                $flaggedNames[] = $name;
            }
        }
        return ['drop' => $drop, 'creatives' => $creatives, 'flagged_creatives' => $flaggedNames];
    }

    public static function ctr(?float $v): string
    {
        return $v === null ? 'n/a' : sprintf('%.2f%%', $v);
    }

    /** @param array{drop:float,creatives:list<array<string,mixed>>,flagged_creatives:list<string>} $res */
    public static function render(array $res): string
    {
        $o = 'creatives: ' . count($res['creatives']) . ', drop threshold: ' . rtrim(rtrim(sprintf('%.4f', $res['drop']), '0'), '.') . "% (set by you)\n";
        foreach ($res['creatives'] as $c) {
            $o .= sprintf(
                "%s: weeks %d, impressions %d, clicks %d, overall CTR %s, first week CTR %s, last week CTR %s, flagged weeks %d, first flagged week %s\n",
                $c['creative'], $c['weeks'], $c['impressions'], $c['clicks'],
                self::ctr($c['overall_ctr']), self::ctr($c['first_ctr']), self::ctr($c['last_ctr']),
                count($c['flags']), $c['flags'] ? $c['flags'][0]['week'] : 'none'
            );
            foreach ($c['flags'] as $f) {
                $o .= sprintf(
                    "  flagged %s: CTR %s against an earlier average of %s (down %.1f%%)\n",
                    $f['week'], self::ctr($f['ctr']), self::ctr($f['earlier_avg']), $f['drop']
                );
            }
        }
        $k = count($res['flagged_creatives']);
        $o .= 'creatives with at least one flagged week: ' . $k . ' of ' . count($res['creatives']);
        $o .= $k ? ' (' . implode(', ', $res['flagged_creatives']) . ")\n" : "\n";
        return $o;
    }

    private static function validDate(string $s): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            return false;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
        return $d !== false && $d->format('Y-m-d') === $s;
    }

    /** @param list<string|null> $cells */
    private static function allBlank(array $cells): bool
    {
        foreach ($cells as $c) {
            if (trim((string) $c) !== '') {
                return false;
            }
        }
        return true;
    }
}
