<?php
declare(strict_types=1);

/**
 * CafeFlow - Predictive Analytics v2 Builder
 *
 * Pure additive normalizer for core/predictive_engine.php:
 * - Quantified factor trace reconciliation (PHP revenue + order conversion)
 * - Empirical ± daily RMSE error band strictly on daily revenue
 * - Matched comparable actual vs expected (never subtracting full day from partial day)
 * - Category projection-only scoping for products and recipe-attributed materials
 */

require_once __DIR__ . '/analytics_common.php';

/**
 * Accumulate daily factor trace structures into a single reconciled period breakdown.
 *
 * @param array<int, array<string, mixed>> $dailyTraces
 * @return array{factors: array<string, mixed>, breakdown: array<int, array<string, mixed>>}
 */
function predictive_v2_aggregate_traces(array $dailyTraces, array $cal, int $daysCount, int $expectedOrders, float $expectedSales): array
{
    $baselineSum = 0.0;
    $trendSum = 0.0;
    $dowSum = 0.0;
    $moySum = 0.0;
    $paydaySum = 0.0;
    $openRatioSum = 0.0;
    $floorRoundSum = 0.0;
    $paydayDays = 0;

    foreach ($dailyTraces as $tr) {
        $ft = $tr['factor_trace'] ?? [];
        $baselineSum += (float) ($ft['baseline_amount'] ?? 0.0);
        $trendSum += (float) ($ft['trend_contribution'] ?? 0.0);
        $dowSum += (float) ($ft['dow_contribution'] ?? 0.0);
        $moySum += (float) ($ft['moy_contribution'] ?? 0.0);
        $paydaySum += (float) ($ft['payday_contribution'] ?? 0.0);
        $openRatioSum += (float) ($ft['operating_ratio_contribution'] ?? 0.0);
        $floorRoundSum += (float) ($ft['floor_rounding_reconciliation'] ?? 0.0);
        if (!empty($tr['is_payday'])) {
            $paydayDays++;
        }
    }

    $b = round($baselineSum, 2);
    $t = round($trendSum, 2);
    $d = round($dowSum, 2);
    $m = round($moySum, 2);
    $p = round($paydaySum, 2);
    $o = round($openRatioSum, 2);
    $fr = round($expectedSales - ($b + $t + $d + $m + $p + $o), 2);

    $r1 = round($b + $t, 2);
    $r2 = round($r1 + $d, 2);
    $r3 = round($r2 + $m, 2);
    $r4 = round($r3 + $p, 2);
    $r5 = round($r4 + $o, 2);
    $r6 = round($r5 + $fr, 2);

    $singleTrace = $daysCount === 1 ? ($dailyTraces[0]['factor_trace'] ?? []) : null;
    $grandAov = round((float) ($cal['grand_aov'] ?? 0.0), 2);
    $impliedAov = $expectedOrders > 0 ? round($expectedSales / $expectedOrders, 2) : null;

    $factors = [
        'days_aggregated'              => $daysCount,
        'period_baseline_mean_php'     => $b,
        'daily_baseline_mean_php'      => round((float) ($cal['grand_daily_mean'] ?? 0.0), 2),
        'trend_contribution_php'       => $t,
        'trend_slope_daily_php'        => round((float) ($cal['trend_slope_daily'] ?? 0.0), 2),
        'dow_contribution_php'         => $d,
        'moy_contribution_php'         => $m,
        'payday_contribution_php'      => $p,
        'payday_days_in_horizon'       => $paydayDays,
        'operating_ratio_contribution_php' => $o,
        'floor_rounding_reconciliation_php' => $fr,
        'reconciled_expected_sales_php'=> $r6,
        'reconciliation_delta_php'     => round($expectedSales - $r6, 2),
        'order_conversion' => [
            'grand_aov_php'        => $grandAov,
            'horizon_implied_aov_php' => $impliedAov,
            'expected_orders'      => $expectedOrders,
            'dow_aov_php'          => $singleTrace['dow_aov'] ?? null,
            'dow_aov_multiplier'   => $singleTrace['dow_aov_multiplier'] ?? null,
            'note'                 => 'Orders are derived by dividing daily revenue projections by weekday/weekend-adjusted historical AOV (1.08x Fri-Sun, 0.96x Mon-Thu), then rounding cleanly.',
        ],
    ];

    $breakdown = [
        [
            'step'              => 'baseline',
            'label'             => $daysCount === 1 ? 'Winsorized Daily Baseline' : "Period Baseline ({$daysCount} days × Daily Mean)",
            'applied_factor'    => $daysCount === 1 ? 1.0 : (float) $daysCount,
            'contribution_php'  => $b,
            'running_total_php' => $b,
            'note'              => sprintf('Base mean ₱%s/day calibrated over %d operating days.', number_format((float) ($cal['grand_daily_mean'] ?? 0.0), 2), (int) ($cal['training_days'] ?? 0)),
        ],
        [
            'step'              => 'trend',
            'label'             => 'Linear Trend Adjustment',
            'applied_factor'    => $singleTrace ? ($singleTrace['days_delta_clamped'] ?? 0) : null,
            'contribution_php'  => $t,
            'running_total_php' => $r1,
            'note'              => sprintf('60-day daily slope %s₱%.2f/day clamped to [-60, +120] day offset.', (($cal['trend_slope_daily'] ?? 0) >= 0 ? '+' : '-'), abs((float) ($cal['trend_slope_daily'] ?? 0.0))),
        ],
        [
            'step'              => 'dow',
            'label'             => 'Day-of-Week Pattern',
            'applied_factor'    => $singleTrace ? round((float) ($singleTrace['dow_factor'] ?? 1.0), 4) : null,
            'contribution_php'  => $d,
            'running_total_php' => $r2,
            'note'              => 'Reflects weekday vs weekend demand multipliers observed in historical orders.',
        ],
        [
            'step'              => 'moy',
            'label'             => 'Monthly Seasonality Factor',
            'applied_factor'    => $singleTrace ? round((float) ($singleTrace['moy_factor'] ?? 1.0), 4) : null,
            'contribution_php'  => $m,
            'running_total_php' => $r3,
            'note'              => !empty($cal['has_full_year_history'])
                ? 'Empirical month-of-year indices from full-year history.'
                : 'Dampened month indices due to partial-year training window (<360 days).',
        ],
        [
            'step'              => 'payday',
            'label'             => 'Payday Lift (15th, 30th, 31st)',
            'applied_factor'    => $singleTrace ? round((float) ($singleTrace['payday_factor'] ?? 1.0), 4) : null,
            'contribution_php'  => $p,
            'running_total_php' => $r4,
            'note'              => $paydayDays > 0
                ? sprintf('%d payday %s in horizon (+%.1f%% calibrated lift).', $paydayDays, $paydayDays === 1 ? 'date' : 'dates', (float) ($cal['payday_lift_pct'] ?? 0.0))
                : 'No payday dates (15th/30th/31st) fall inside this horizon.',
        ],
        [
            'step'              => 'operating_ratio',
            'label'             => 'Operating-Day Frequency',
            'applied_factor'    => $singleTrace ? round((float) ($singleTrace['open_ratio'] ?? 1.0), 4) : null,
            'contribution_php'  => $o,
            'running_total_php' => $r5,
            'note'              => $daysCount === 1 && ($singleTrace['open_ratio'] ?? 1.0) == 1.0
                ? 'Single-day conditional forecast assumes the cafe is open (ratio 1.00).'
                : 'Multi-day/month projections scale by historical open-day ratio in month.',
        ],
        [
            'step'              => 'floor_rounding',
            'label'             => 'Floor & Currency Reconciliation',
            'applied_factor'    => 1.0,
            'contribution_php'  => $fr,
            'running_total_php' => $r6,
            'note'              => 'Applies minimum ₱200/day active-day floor and 2-decimal centavo rounding.',
        ],
    ];

    return ['factors' => $factors, 'breakdown' => $breakdown];
}

/**
 * Scope already-allocated full-catalog products and recipe-attributed materials
 * without changing total expected revenue or overall stockout risk.
 */
function predictive_v2_scope_products_and_materials(
    array $productsSold,
    array $materialsConsumed,
    string $categoryFilter
): array {
    $allItems = $productsSold['items'] ?? [];
    $allMats = $materialsConsumed['items'] ?? [];
    $fullExpectedUnits = (int) ($productsSold['total_expected_units'] ?? 0);

    if ($categoryFilter === 'all') {
        return [
            'products' => [
                'scope_category'              => 'all',
                'full_catalog_expected_units' => $fullExpectedUnits,
                'total_expected_units'        => $fullExpectedUnits,
                'total_actual_units'          => $productsSold['total_actual_units'] ?? null,
                'items'                       => $allItems,
            ],
            'materials' => [
                'scope_category' => 'all',
                'scope_note'     => 'Full-menu expected ingredient consumption across all categories.',
                'summary'        => $materialsConsumed['summary'] ?? [],
                'items'          => $allMats,
            ],
        ];
    }

    $scopedProds = [];
    $sumExpUnits = 0;
    $sumActUnits = 0;
    $hasAct = false;
    $rank = 1;
    foreach ($allItems as $p) {
        $macro = $p['macro_category'] ?? cf_analytics_macro_category($p['category'] ?? '');
        if ($macro !== $categoryFilter) {
            continue;
        }
        $pCopy = $p;
        $pCopy['scoped_rank'] = $rank++;
        $scopedProds[] = $pCopy;
        $sumExpUnits += (int) ($p['expected_units'] ?? 0);
        if ($p['actual_units'] !== null) {
            $hasAct = true;
            $sumActUnits += (int) $p['actual_units'];
        }
    }

    // Recalculate scoped percentage share relative to full catalog units (keep share_pct clear)
    foreach ($scopedProds as &$sp) {
        $sp['scoped_share_pct'] = $sumExpUnits > 0
            ? round(((int) ($sp['expected_units'] ?? 0) / $sumExpUnits) * 100.0, 1)
            : 0.0;
    }
    unset($sp);

    $scopedMats = [];
    $totBeansG = 0.0;
    $totMilkMl = 0.0;
    $totCupsPcs = 0;
    $totLidsPcs = 0;
    $totStrawsPcs = 0;
    $criticalCount = 0;
    $lowStockCount = 0;

    foreach ($allMats as $m) {
        $byCat = $m['expected_by_category'] ?? null;
        $catAmt = $byCat !== null ? (float) ($byCat[$categoryFilter] ?? 0.0) : 0.0;
        if ($catAmt <= 0.0) {
            continue;
        }
        $mCopy = $m;
        $mCopy['overall_expected_amount'] = (float) ($m['expected_amount'] ?? 0.0);
        $mCopy['expected_amount'] = round($catAmt, 2);
        $mCopy['overall_status'] = $m['status'] ?? 'Healthy';
        $scopedMats[] = $mCopy;

        $nl = strtolower((string) ($m['name'] ?? ''));
        if (str_contains($nl, 'bean')) $totBeansG += $catAmt;
        elseif (str_contains($nl, 'milk') && !str_contains($nl, 'tea')) $totMilkMl += $catAmt;
        elseif (str_contains($nl, 'cup')) $totCupsPcs += (int) round($catAmt);
        elseif (str_contains($nl, 'lid')) $totLidsPcs += (int) round($catAmt);
        elseif (str_contains($nl, 'straw')) $totStrawsPcs += (int) round($catAmt);

        if (($m['status_class'] ?? '') === 'critical') $criticalCount++;
        elseif (($m['status_class'] ?? '') === 'warning') $lowStockCount++;
    }

    usort($scopedMats, static function (array $a, array $b): int {
        $rankClass = static fn(string $sc): int => $sc === 'critical' ? 0 : ($sc === 'warning' ? 1 : 2);
        $cmp = $rankClass((string) ($a['status_class'] ?? '')) <=> $rankClass((string) ($b['status_class'] ?? ''));
        if ($cmp !== 0) return $cmp;
        return ($b['expected_amount'] <=> $a['expected_amount']);
    });

    return [
        'products' => [
            'scope_category'              => $categoryFilter,
            'full_catalog_expected_units' => $fullExpectedUnits,
            'total_expected_units'        => $sumExpUnits,
            'total_actual_units'          => $hasAct ? $sumActUnits : null,
            'items'                       => $scopedProds,
        ],
        'materials' => [
            'scope_category' => $categoryFilter,
            'scope_note'     => 'Showing projected ingredient burn attributed to ' . $categoryFilter . ' only. Physical stock and Days Until Stockout always reflect full-menu consumption across shared ingredients.',
            'summary'        => [
                'total_beans_g'        => round($totBeansG, 1),
                'total_milk_ml'        => round($totMilkMl, 1),
                'total_cups_pcs'       => $totCupsPcs,
                'total_lids_pcs'       => $totLidsPcs,
                'total_straws_pcs'     => $totStrawsPcs,
                'critical_items_count' => $criticalCount,
                'low_stock_count'      => $lowStockCount,
            ],
            'items' => $scopedMats,
        ],
    ];
}

/**
 * Attach additive analytics_v2 block to any predictive_generate_report() payload.
 *
 * @param array<string, mixed> $baseReport
 * @param array<string, mixed> $cal
 * @param array<int, array<string, mixed>> $dailyTraces
 * @param array<int, array<string, mixed>> $seriesV2
 */
function predictive_v2_build_payload(
    array $baseReport,
    array $cal,
    array $dailyTraces,
    array $seriesV2,
    string $granularity,
    string $categoryFilter,
    string $todayStr
): array {
    $cutoffStr = (string) ($cal['observation_cutoff'] ?? $todayStr);
    $evalRmse = (float) ($cal['eval_metrics']['rmse'] ?? 0.0);
    $bandSupported = ($granularity === 'daily' && $evalRmse > 0.0);

    $expSales = (float) ($baseReport['sales_forecast']['expected_sales'] ?? 0.0);
    $expOrders = (int) ($baseReport['sales_forecast']['expected_orders'] ?? 0);

    // Aggregate matched comparable metrics directly from normalized seriesV2
    $compActRev = 0.0;
    $compExpRev = 0.0;
    $compActOrd = 0;
    $compExpOrd = 0;
    $compCountRev = 0;
    $compCountOrd = 0;
    $obsCount = 0;
    $partialCount = 0;
    $futureCount = 0;
    $unobservedCount = 0;
    $inSampleCount = 0;
    $outSampleCount = 0;
    $cutoffKey = null;

    foreach ($seriesV2 as $idx => &$pt) {
        $st = $pt['status'] ?? 'future';
        if ($st === 'observed') $obsCount++;
        elseif ($st === 'partial') $partialCount++;
        elseif ($st === 'unobserved') $unobservedCount++;
        else $futureCount++;

        $ptBasis = $pt['forecast_basis'] ?? 'out_of_sample';
        if ($ptBasis === 'retrospective_in_sample') {
            $inSampleCount++;
            $cutoffKey = $pt['key'];
        } elseif ($ptBasis === 'mixed_retrospective_and_out_of_sample') {
            $inSampleCount++;
            $outSampleCount++;
            $cutoffKey = $pt['key'];
        } else {
            $outSampleCount++;
        }

        if ($bandSupported && $pt['expected_revenue'] !== null) {
            $eVal = (float) $pt['expected_revenue'];
            $pt['lower_revenue'] = round(max(0.0, $eVal - $evalRmse), 2);
            $pt['upper_revenue'] = round($eVal + $evalRmse, 2);
        } else {
            $pt['lower_revenue'] = null;
            $pt['upper_revenue'] = null;
        }
        $pt['lower_orders'] = null;
        $pt['upper_orders'] = null;

        if ($pt['actual_revenue'] !== null && $pt['expected_comparable_revenue'] !== null) {
            $compCountRev++;
            $compActRev += (float) $pt['actual_revenue'];
            $compExpRev += (float) $pt['expected_comparable_revenue'];
            $pt['residual_revenue'] = round((float) $pt['actual_revenue'] - (float) $pt['expected_comparable_revenue'], 2);
        } else {
            $pt['residual_revenue'] = null;
        }

        if ($pt['actual_orders'] !== null && $pt['expected_comparable_orders'] !== null) {
            $compCountOrd++;
            $compActOrd += (int) $pt['actual_orders'];
            $compExpOrd += (int) $pt['expected_comparable_orders'];
            $pt['residual_orders'] = (int) $pt['actual_orders'] - (int) $pt['expected_comparable_orders'];
        } else {
            $pt['residual_orders'] = null;
        }
    }
    unset($pt);

    $compActRevOut = $compCountRev > 0 ? round($compActRev, 2) : null;
    $compExpRevOut = $compCountRev > 0 ? round($compExpRev, 2) : null;
    $compActOrdOut = $compCountOrd > 0 ? $compActOrd : null;
    $compExpOrdOut = $compCountOrd > 0 ? $compExpOrd : null;

    $varAmt = ($compActRevOut !== null && $compExpRevOut !== null)
        ? round($compActRevOut - $compExpRevOut, 2)
        : null;
    $varPct = ($varAmt !== null && $compExpRevOut !== null && $compExpRevOut > 0.0)
        ? round(($varAmt / $compExpRevOut) * 100.0, 2)
        : null;

    $ordVarAmt = ($compActOrdOut !== null && $compExpOrdOut !== null)
        ? ($compActOrdOut - $compExpOrdOut)
        : null;
    $ordVarPct = ($ordVarAmt !== null && $compExpOrdOut !== null && $compExpOrdOut > 0)
        ? round(($ordVarAmt / $compExpOrdOut) * 100.0, 2)
        : null;

    $unavailReason = null;
    if ($compCountRev === 0) {
        if ($futureCount === count($seriesV2)) {
            $unavailReason = 'Forecast horizon is entirely beyond observation cutoff (' . $cutoffStr . '); actuals are null.';
        } elseif ($partialCount > 0) {
            $unavailReason = 'Current period is still in progress and cannot be fairly subtracted against a full-day forecast.';
        } else {
            $unavailReason = 'No matched comparable observations are available inside this horizon.';
        }
    }

    $daysCount = (int) ($baseReport['period']['days_count'] ?? 1);
    $traceAgg = predictive_v2_aggregate_traces($dailyTraces, $cal, $daysCount, $expOrders, $expSales);
    $scopedProdMat = predictive_v2_scope_products_and_materials(
        $baseReport['products_sold'] ?? [],
        $baseReport['materials_consumed'] ?? [],
        $categoryFilter
    );

    $basisSummary = ($inSampleCount > 0 && $outSampleCount > 0)
        ? 'mixed_retrospective_and_out_of_sample'
        : ($inSampleCount > 0 ? 'retrospective_in_sample' : 'out_of_sample');

    $bandReason = $bandSupported
        ? null
        : ($granularity !== 'daily'
            ? 'Daily revenue RMSE is calibrated at full-day resolution and is omitted on hourly/monthly or order-count views.'
            : 'Insufficient holdout error calibration to compute daily RMSE band.');

    // Build dynamic fact-only insights
    $insights = [];
    $f = $traceAgg['factors'];
    $insights[] = cf_analytics_insight(
        'factor_decomposition',
        'model',
        'info',
        true,
        'Quantified Model Drivers',
        sprintf(
            'Period baseline ₱%s + trend %s₱%s + weekday %s₱%s + month %s₱%s + payday %s₱%s + open-ratio %s₱%s + floor/round %s₱%s = ₱%s total forecast.',
            number_format($f['period_baseline_mean_php'], 2),
            $f['trend_contribution_php'] >= 0 ? '+' : '-',
            number_format(abs($f['trend_contribution_php']), 2),
            $f['dow_contribution_php'] >= 0 ? '+' : '-',
            number_format(abs($f['dow_contribution_php']), 2),
            $f['moy_contribution_php'] >= 0 ? '+' : '-',
            number_format(abs($f['moy_contribution_php']), 2),
            $f['payday_contribution_php'] >= 0 ? '+' : '-',
            number_format(abs($f['payday_contribution_php']), 2),
            $f['operating_ratio_contribution_php'] >= 0 ? '+' : '-',
            number_format(abs($f['operating_ratio_contribution_php']), 2),
            $f['floor_rounding_reconciliation_php'] >= 0 ? '+' : '-',
            number_format(abs($f['floor_rounding_reconciliation_php']), 2),
            number_format($expSales, 2)
        ),
        $f
    );

    if ($compCountRev > 0 && $varAmt !== null) {
        $dir = $varAmt >= 0 ? 'above' : 'below';
        $sev = ($varPct !== null && abs($varPct) >= 15) ? ($varAmt >= 0 ? 'positive' : 'warning') : 'info';
        $insights[] = cf_analytics_insight(
            'comparable_variance',
            'variance',
            $sev,
            true,
            'Matched Actual vs Expected Variance',
            sprintf(
                'Across %d matched %s, observed revenue (₱%s) ran %s₱%s (%s%s%%) %s matched expected revenue (₱%s).',
                $compCountRev,
                $compCountRev === 1 ? 'bucket' : 'buckets',
                number_format((float) $compActRevOut, 2),
                $varAmt >= 0 ? '+' : '-',
                number_format(abs($varAmt), 2),
                $varPct !== null ? ($varPct >= 0 ? '+' : '') : '',
                $varPct !== null ? number_format($varPct, 1) : 'N/A',
                $dir,
                number_format((float) $compExpRevOut, 2)
            ),
            ['variance_amount' => $varAmt, 'variance_pct' => $varPct, 'matched_buckets' => $compCountRev]
        );
    } else {
        $insights[] = cf_analytics_insight(
            'comparable_variance',
            'variance',
            'muted',
            false,
            'Matched Actual vs Expected Variance',
            $unavailReason ?? 'Variance unavailable.',
            ['matched_buckets' => 0],
            $unavailReason
        );
    }

    $insights[] = cf_analytics_insight(
        'uncertainty_and_basis',
        'evaluation',
        'info',
        true,
        'Error Range & Observation Cutoff',
        sprintf(
            'Calibrated on %d historical days up to %s (Holdout MAE: ₱%.2f/day, RMSE: ₱%.2f/day, WAPE: %.1f%%). %s',
            (int) ($cal['training_days'] ?? 0),
            $cutoffStr,
            (float) ($cal['eval_metrics']['mae'] ?? 0.0),
            $evalRmse,
            (float) ($cal['eval_metrics']['wape_pct'] ?? 0.0),
            $bandSupported
                ? 'Shaded ± daily RMSE band shows empirical historical error range (not a statistical confidence level).'
                : ($bandReason ?? '')
        ),
        [
            'mae'           => $cal['eval_metrics']['mae'] ?? null,
            'rmse'          => $evalRmse,
            'wape_pct'      => $cal['eval_metrics']['wape_pct'] ?? null,
            'band_shown'    => $bandSupported,
            'forecast_basis'=> $basisSummary,
        ]
    );

    if ($categoryFilter !== 'all') {
        $insights[] = cf_analytics_insight(
            'category_projection_scope',
            'scope',
            'info',
            true,
            'Category Projection Filter Active',
            sprintf(
                'Product & ingredient lists are scoped to %s projections (%d of %d expected units). Total sales forecast (₱%s) and overall inventory stockout burn remain full-menu.',
                ucfirst($categoryFilter),
                $scopedProdMat['products']['total_expected_units'],
                $scopedProdMat['products']['full_catalog_expected_units'],
                number_format($expSales, 2)
            ),
            ['category' => $categoryFilter]
        );
    }

    // Prescriptive Stocking & Prep Action (strictly grounded in recipe burn + peak hour)
    $matItems = $scopedProdMat['materials']['items'] ?? [];
    $criticalNames = [];
    $lowNames = [];
    foreach ($matItems as $mi) {
        $sc = (string) ($mi['status_class'] ?? 'healthy');
        if ($sc === 'critical' && count($criticalNames) < 3) {
            $criticalNames[] = (string) $mi['name'];
        } elseif (($sc === 'warning' || $sc === 'monitor') && count($lowNames) < 3) {
            $lowNames[] = (string) $mi['name'];
        }
    }
    $peakHourLbl = (string) (($baseReport['peak_demand']['peak_hour']['label'] ?? '') ?: 'peak rush');
    $topExpNames = implode(', ', array_map(
        static fn($x) => (string) ($x['name'] ?? ''),
        array_slice($scopedProdMat['products']['items'] ?? [], 0, 3)
    ));
    if (!empty($criticalNames)) {
        $rxSev = 'warning';
        $rxMsg = sprintf(
            'Urgent reorder needed for <7-day stock items (%s). Pre-stage %s ahead of %s.',
            implode(', ', $criticalNames),
            $topExpNames !== '' ? $topExpNames : 'top forecasted SKUs',
            $peakHourLbl
        );
    } elseif (!empty($lowNames)) {
        $rxSev = 'info';
        $rxMsg = sprintf(
            'Schedule replenishment for low-runway items (%s) and pre-batch %s before %s.',
            implode(', ', $lowNames),
            $topExpNames !== '' ? $topExpNames : 'top forecasted SKUs',
            $peakHourLbl
        );
    } else {
        $rxSev = 'positive';
        $rxMsg = sprintf(
            'All scoped supplies cover projected burn (>14 days); focus station prep on %s before %s.',
            $topExpNames !== '' ? $topExpNames : 'top forecasted SKUs',
            $peakHourLbl
        );
    }
    $insights[] = cf_analytics_insight(
        'prescriptive_reorder',
        'prescriptive',
        $rxSev,
        true,
        'Prescriptive Stock & Prep Action',
        $rxMsg,
        [
            'critical_count' => count($criticalNames),
            'low_count'      => count($lowNames),
            'peak_hour'      => $peakHourLbl,
        ],
        null,
        'prescriptive'
    );

    return [
        'schema_version' => 2,
        'kind'           => 'forecast',
        'timezone'       => 'Asia/Manila',
        'currency'       => 'PHP',
        'period'         => [
            'start_date'  => $baseReport['period']['start_date'],
            'end_date'    => $baseReport['period']['end_date'],
            'days'        => $daysCount,
            'granularity' => $granularity,
        ],
        'filters' => [
            'category'     => $categoryFilter,
            'filter_scope' => 'product_and_material_projections_only',
        ],
        'coverage' => [
            'observation_cutoff'    => $cutoffStr,
            'today_manila'          => $todayStr,
            'first_tx_date'         => $cal['first_tx_date'] ?? null,
            'latest_tx_date'        => $cal['latest_tx_date'] ?? null,
            'training_days'         => (int) ($cal['training_days'] ?? 0),
            'has_full_year_history' => (bool) ($cal['has_full_year_history'] ?? false),
            'observed_buckets'      => $obsCount,
            'partial_buckets'       => $partialCount,
            'future_buckets'        => $futureCount,
            'unobserved_buckets'    => $unobservedCount,
            'in_sample_buckets'     => $inSampleCount,
            'out_of_sample_buckets' => $outSampleCount,
            'forecast_basis'        => $basisSummary,
            'cutoff_marker_key'     => $cutoffKey,
        ],
        'kpis' => [
            'expected_revenue'            => $expSales,
            'expected_orders'             => $expOrders,
            'expected_aov'                => $baseReport['sales_forecast']['expected_aov'] ?? null,
            'actual_revenue'              => $compActRevOut,
            'actual_orders'               => $compActOrdOut,
            'expected_comparable_revenue' => $compExpRevOut,
            'expected_comparable_orders'  => $compExpOrdOut,
            'variance_amount'             => $varAmt,
            'variance_pct'                => $varPct,
            'orders_variance_amount'      => $ordVarAmt,
            'orders_variance_pct'         => $ordVarPct,
            'comparison_available'        => $compCountRev > 0,
            'variance_unavailable_reason' => $unavailReason,
        ],
        'series' => $seriesV2,
        'model'  => [
            'evaluation' => [
                'algorithm'     => $baseReport['model_evaluation']['algorithm'] ?? 'Multi-Seasonal Decomposition & Linear Trend Regression',
                'mae'           => $cal['eval_metrics']['mae'] ?? null,
                'rmse'          => $cal['eval_metrics']['rmse'] ?? null,
                'wape_pct'      => $cal['eval_metrics']['wape_pct'] ?? null,
                'accuracy_pct'  => $cal['eval_metrics']['accuracy_pct'] ?? null,
                'error_unit'    => 'PHP_per_day',
                'basis'         => 'trailing_holdout_daily_revenue',
            ],
            'band' => [
                'method'                       => 'expected_plus_minus_rmse',
                'label'                        => 'Typical forecast error range (± daily RMSE)',
                'statistical_confidence_level' => null,
                'supported_granularities'      => ['daily'],
                'available'                    => $bandSupported,
                'reason'                       => $bandReason,
            ],
            'factors'          => $traceAgg['factors'],
            'factor_breakdown' => $traceAgg['breakdown'],
        ],
        'products'  => $scopedProdMat['products'],
        'materials' => $scopedProdMat['materials'],
        'insights'  => $insights,
    ];
}
