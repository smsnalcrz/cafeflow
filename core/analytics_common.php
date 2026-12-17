<?php
declare(strict_types=1);

/**
 * CafeFlow - Shared Analytics Pure Helpers
 *
 * Dual-engine portable helpers (MariaDB 10.4+ & PostgreSQL 17+) for
 * Asia/Manila bucketing, category classification, deterministic cent
 * attribution, growth math, and structured narrative facts.
 */

require_once __DIR__ . '/db.php';

function cf_analytics_tz(): DateTimeZone
{
    static $tz = null;
    if ($tz === null) {
        $tz = new DateTimeZone('Asia/Manila');
    }
    return $tz;
}

/**
 * Normalize raw menu category into 'drinks' or 'snacks' (matching legacy SQL & Excel rules).
 */
function cf_analytics_macro_category(?string $category): string
{
    $c = strtolower(trim((string) $category));
    if (
        in_array($c, ['coffee', 'milk series', 'milk tea', 'fruit tea / lemonade'], true)
        || str_contains($c, 'drink')
        || str_contains($c, 'coffee')
        || str_contains($c, 'tea')
        || str_contains($c, 'beverage')
        || str_contains($c, 'lemonade')
        || str_contains($c, 'milk')
    ) {
        return 'drinks';
    }
    return 'snacks';
}

/**
 * Portable SQL CASE fragment classifying a category expression as 'drinks' or 'snacks'.
 * Caller must pass only hardcoded/allowlisted column SQL expressions.
 */
function cf_analytics_macro_category_sql(string $catExpr = "COALESCE(p.category, 'Other')"): string
{
    return "CASE
        WHEN LOWER({$catExpr}) IN ('coffee', 'milk series', 'milk tea', 'fruit tea / lemonade')
             OR LOWER({$catExpr}) LIKE '%drink%'
             OR LOWER({$catExpr}) LIKE '%coffee%'
             OR LOWER({$catExpr}) LIKE '%tea%'
             OR LOWER({$catExpr}) LIKE '%beverage%'
             OR LOWER({$catExpr}) LIKE '%lemonade%'
             OR LOWER({$catExpr}) LIKE '%milk%'
        THEN 'drinks'
        ELSE 'snacks'
    END";
}

/**
 * Resolve uniform analytics granularity from inclusive calendar day span.
 * 1 day => 'hourly'; 2..90 days => 'daily'; 91+ days => 'monthly'.
 */
function cf_analytics_granularity(int $days): string
{
    if ($days <= 1) {
        return 'hourly';
    }
    if ($days <= 90) {
        return 'daily';
    }
    return 'monthly';
}

function cf_analytics_safe_div(?float $num, ?float $den, int $precision = 2): ?float
{
    if ($num === null || $den === null || abs($den) < 1e-12) {
        return null;
    }
    return round($num / $den, $precision);
}

/**
 * Percentage growth helper. Never divides by zero or invents growth without baseline.
 */
function cf_analytics_growth_pct(?float $current, ?float $previous): ?float
{
    if ($current === null || $previous === null || $previous <= 0.0) {
        return null;
    }
    return round((($current - $previous) / $previous) * 100.0, 2);
}

/**
 * Deterministic Hamilton (largest-remainder) integer-cent allocator.
 * Guarantees returned values sum exactly to $totalCents.
 *
 * @param array<int|string, int|float> $weights
 * @return array<int|string, int>
 */
function cf_analytics_allocate_cents(int $totalCents, array $weights): array
{
    $keys = array_keys($weights);
    if (empty($keys)) {
        return [];
    }

    $out = [];
    foreach ($keys as $k) {
        $out[$k] = 0;
    }
    if ($totalCents === 0) {
        return $out;
    }

    $sumWeights = 0.0;
    foreach ($weights as $w) {
        $sumWeights += max(0.0, (float) $w);
    }

    if ($sumWeights <= 0.0) {
        $n = count($keys);
        $sign = $totalCents < 0 ? -1 : 1;
        $absTotal = abs($totalCents);
        $base = intdiv($absTotal, $n);
        $rem = $absTotal % $n;
        $sortedKeys = $keys;
        usort($sortedKeys, static fn($a, $b): int => strcmp((string) $a, (string) $b));
        foreach ($sortedKeys as $idx => $k) {
            $out[$k] = $sign * ($base + ($idx < $rem ? 1 : 0));
        }
        return $out;
    }

    $sign = $totalCents < 0 ? -1 : 1;
    $absTotal = abs($totalCents);
    $remainders = [];
    $assigned = 0;
    foreach ($keys as $k) {
        $w = max(0.0, (float) $weights[$k]);
        $exact = ($absTotal * $w) / $sumWeights;
        $fl = (int) floor($exact);
        $out[$k] = $fl;
        $remainders[$k] = $exact - $fl;
        $assigned += $fl;
    }

    $leftover = max(0, $absTotal - $assigned);
    if ($leftover > 0) {
        $order = $keys;
        usort($order, static function ($a, $b) use ($remainders): int {
            $cmp = $remainders[$b] <=> $remainders[$a];
            if ($cmp !== 0) {
                return $cmp;
            }
            return strcmp((string) $a, (string) $b);
        });
        $idx = 0;
        $n = count($order);
        while ($leftover > 0 && $n > 0) {
            $out[$order[$idx % $n]]++;
            $leftover--;
            $idx++;
        }
    }

    if ($sign < 0) {
        foreach ($out as $k => $v) {
            $out[$k] = -$v;
        }
    }
    return $out;
}

/**
 * Reject non-scalar (array) GET parameters before any string cast.
 */
function cf_analytics_validate_scalar_params(array $source, array $keys, int $status = 400): void
{
    foreach ($keys as $qp) {
        if (isset($source[$qp]) && !is_string($source[$qp])) {
            fail($status, "Invalid {$qp} parameter.");
        }
    }
}

/**
 * Resolve legacy and normalized parameter aliases (e.g. 'start' vs 'start_date').
 * Rejects conflicting non-empty values.
 */
function cf_analytics_resolve_alias(array $source, string $legacyKey, string $newKey, int $status = 400): ?string
{
    $a = isset($source[$legacyKey]) ? trim((string) $source[$legacyKey]) : '';
    $b = isset($source[$newKey]) ? trim((string) $source[$newKey]) : '';
    if ($a !== '' && $b !== '' && $a !== $b) {
        fail($status, "Conflicting {$legacyKey} and {$newKey} parameters.");
    }
    if ($b !== '') {
        return $b;
    }
    return $a !== '' ? $a : null;
}

function cf_analytics_parse_iso_date(?string $str, ?DateTimeZone $tz = null): ?DateTimeImmutable
{
    $clean = cf_valid_iso_date($str, 2000, 2100);
    if ($clean === null) {
        return null;
    }
    $tz = $tz ?? cf_analytics_tz();
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $clean, $tz);
    return ($dt && $dt->format('Y-m-d') === $clean) ? $dt : null;
}

function cf_analytics_hour_label(int $hour): string
{
    $h = $hour % 24;
    if ($h === 0) {
        return '12 AM';
    }
    if ($h < 12) {
        return $h . ' AM';
    }
    if ($h === 12) {
        return '12 PM';
    }
    return ($h - 12) . ' PM';
}

function cf_analytics_dataset_type(int $realOrders, int $mockOrders): string
{
    if ($realOrders + $mockOrders <= 0) {
        return 'empty';
    }
    if ($realOrders > 0 && $mockOrders > 0) {
        return 'mixed';
    }
    return $mockOrders > 0 ? 'mock' : 'real';
}

/**
 * Build a uniform structured insight record.
 */
function cf_analytics_insight(
    string $id,
    string $type,
    string $severity,
    bool $available,
    string $title,
    string $message,
    array $metrics = [],
    ?string $reason = null,
    ?string $stage = null
): array {
    $resolvedStage = $stage ?? match ($type) {
        'kpi', 'payment', 'coverage', 'scope' => 'descriptive',
        'comparison', 'distribution', 'product_mix', 'variance' => 'diagnostic',
        'model', 'evaluation', 'forecast' => 'predictive',
        'prescriptive', 'action' => 'prescriptive',
        default => 'descriptive',
    };
    return [
        'id'        => $id,
        'type'      => $type,
        'stage'     => $resolvedStage,
        'severity'  => $severity,
        'available' => $available,
        'title'     => $title,
        'message'   => $message,
        'metrics'   => $metrics,
        'reason'    => $reason,
    ];
}
