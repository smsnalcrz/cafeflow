<?php
declare(strict_types=1);

/**
 * CafeFlow - Normalized Sales Report Engine (analytics_v2)
 *
 * Computes composable payment_method / category filtered sales metrics,
 * proportional transaction net revenue attribution (cent-reconciled),
 * complete chronological calendar series, matched prior-period comparisons,
 * and structured facts for api/report.php without changing legacy contracts.
 */

require_once __DIR__ . '/analytics_common.php';

/**
 * Run unified scoped sales query for an arbitrary half-open [start, end) Manila interval.
 * Computes both unfiltered bucket activity counts (to separate observed zero vs unobserved)
 * and scoped revenue/orders/units/payments/products using deterministic cent attribution.
 *
 * @return array<string, mixed>
 */
function cf_report_scan_window(
    PDO $pdo,
    string $startStr,
    string $endStr,
    string $granularity,
    string $paymentFilter,
    string $categoryFilter,
    string $mockFilterSql = ''
): array {
    $tsCol = db_qi($pdo, 'timestamp');
    $tTsCol = 't.' . $tsCol;

    $paySql = '';
    if ($paymentFilter === 'cash') {
        $paySql = " AND t.payment_method = 'Cash'";
    } elseif ($paymentFilter === 'gcash') {
        $paySql = " AND t.payment_method = 'GCash'";
    }

    // 1. Direct transaction scan (unfiltered by category/payment so we know real store activity
    //    AND preserve exact legacy transaction totals for synthetic tx without items)
    $txSql = "SELECT t.transaction_id,
                     {$tTsCol} AS tx_ts,
                     t.total_amount,
                     t.discount,
                     t.payment_method,
                     t.status,
                     t.is_mock
                FROM transactions t
               WHERE {$tTsCol} >= :start AND {$tTsCol} < :end {$mockFilterSql}
               ORDER BY {$tTsCol} ASC, t.transaction_id ASC";
    $txStmt = $pdo->prepare($txSql);
    $txStmt->execute([':start' => $startStr, ':end' => $endStr]);
    $txRows = $txStmt->fetchAll(PDO::FETCH_ASSOC);

    $unfilteredBucketOrders = [];
    $unfilteredDaysSet = [];
    $unfilteredTotalOrders = 0;

    $txMeta = [];
    $statusCounts = ['pending' => 0, 'cancelled' => 0, 'voided' => 0];

    foreach ($txRows as $tx) {
        $txId = (int) $tx['transaction_id'];
        $status = (string) ($tx['status'] ?? '');
        $pmRaw = trim((string) ($tx['payment_method'] ?? ''));
        $pmKey = match ($pmRaw) {
            'Cash'  => 'cash',
            'GCash' => 'gcash',
            default => 'other_payment',
        };
        $payMatches = ($paymentFilter === 'all') || ($pmKey === $paymentFilter);

        if ($status !== 'Completed') {
            if ($payMatches) {
                if ($status === 'Pending') {
                    $statusCounts['pending']++;
                } elseif ($status === 'Cancelled') {
                    $statusCounts['cancelled']++;
                } elseif ($status === 'Voided') {
                    $statusCounts['voided']++;
                }
            }
            continue;
        }

        $ts = (string) $tx['tx_ts'];
        $dayKey = substr($ts, 0, 10);
        $hourNum = (int) substr($ts, 11, 2);
        $monthKey = substr($ts, 0, 7);
        $bucketKey = match ($granularity) {
            'hourly'  => sprintf('%02d:00', $hourNum),
            'monthly' => $monthKey,
            default   => $dayKey,
        };

        $unfilteredTotalOrders++;
        $unfilteredDaysSet[$dayKey] = true;
        $unfilteredBucketOrders[$bucketKey] = ($unfilteredBucketOrders[$bucketKey] ?? 0) + 1;

        $txMeta[$txId] = [
            'tx_ts'         => $ts,
            'day_key'       => $dayKey,
            'hour_num'      => $hourNum,
            'month_key'     => $monthKey,
            'bucket_key'    => $bucketKey,
            'total_cents'   => (int) round(((float) $tx['total_amount']) * 100),
            'discount_cents'=> (int) round(((float) ($tx['discount'] ?? 0.0)) * 100),
            'pm_key'        => $pmKey,
            'pay_matches'   => $payMatches,
            'is_mock'       => ((int) ($tx['is_mock'] ?? 0)) === 1,
        ];
    }

    // 2. Completed item scan for proportional transaction net allocation & SKU attribution
    $itemSql = "SELECT ti.id AS item_row_id,
                       ti.transaction_id,
                       COALESCE(ti.product_id, 0) AS product_id,
                       COALESCE(p.name, ti.product_name, 'Item') AS product_name,
                       COALESCE(p.category, 'Other') AS category,
                       COALESCE(NULLIF(ti.size_code, ''), 'Standard') AS size_code,
                       COALESCE(NULLIF(ti.size_label, ''), 'Standard') AS size_label,
                       COALESCE(ti.size_oz, 0) AS size_oz,
                       ti.quantity,
                       ti.unit_price
                  FROM transaction_items ti
                  JOIN transactions t ON t.transaction_id = ti.transaction_id
                  LEFT JOIN menu_products p ON p.product_id = ti.product_id
                 WHERE {$tTsCol} >= :start AND {$tTsCol} < :end
                   AND t.status = 'Completed' {$mockFilterSql} {$paySql}
                 ORDER BY ti.transaction_id ASC, ti.id ASC";
    $itemStmt = $pdo->prepare($itemSql);
    $itemStmt->execute([':start' => $startStr, ':end' => $endStr]);
    $itemRows = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    $itemsByTx = [];
    foreach ($itemRows as $ir) {
        $itemsByTx[(int) $ir['transaction_id']][] = $ir;
    }

    $scopedOrders = 0;
    $scopedUnits = 0;
    $scopedNetCents = 0;
    $scopedGrossCents = 0;
    $scopedDiscountCents = 0;
    $scopedRealOrders = 0;
    $scopedMockOrders = 0;
    $scopedRealCents = 0;
    $scopedMockCents = 0;
    $scopedPayCents = ['cash' => 0, 'gcash' => 0, 'other_payment' => 0];
    $scopedDaysSet = [];
    $scopedMonthsSet = [];

    $macroSummary = [
        'drinks' => ['units' => 0, 'net_cents' => 0, 'gross_cents' => 0, 'orders' => 0],
        'snacks' => ['units' => 0, 'net_cents' => 0, 'gross_cents' => 0, 'orders' => 0],
    ];

    $bucketStats = []; // keyed by bucket_key
    $dayStats = [];    // keyed by YYYY-MM-DD (used for legacy by_day & best_day)
    $hourStats = [];   // keyed by int 0..23 (used for legacy by_hour)
    $monthStats = [];  // keyed by YYYY-MM (used for legacy monthly_breakdown)

    $productAgg = [];
    $variantAgg = [];
    $subCategoryAgg = [];

    $initBucket = static fn(): array => [
        'orders'        => 0,
        'units'         => 0,
        'net_cents'     => 0,
        'cash_cents'    => 0,
        'gcash_cents'   => 0,
        'other_cents'   => 0,
    ];

    foreach ($txMeta as $txId => $meta) {
        if (!$meta['pay_matches']) {
            continue;
        }

        $txItems = $itemsByTx[$txId] ?? [];
        $txTotalCents = $meta['total_cents'];
        $txDiscountCents = $meta['discount_cents'];

        // Synthetic transaction with zero transaction_items: include only when categoryFilter === 'all'
        if (empty($txItems)) {
            if ($categoryFilter !== 'all') {
                continue;
            }
            $txScopedNet = $txTotalCents;
            $txScopedGross = $txTotalCents + $txDiscountCents;
            $txScopedUnits = 0;
            $txScopedDisc = $txDiscountCents;
        } else {
            $weights = [];
            $grossByRow = [];
            $macroByRow = [];
            $drinksGross = 0;
            $snacksGross = 0;
            $drinksUnits = 0;
            $snacksUnits = 0;

            foreach ($txItems as $idx => $ir) {
                $rowKey = (string) ($ir['item_row_id'] ?? $idx);
                $qty = max(0, (int) $ir['quantity']);
                $lineGross = (int) round(((float) $ir['unit_price']) * $qty * 100);
                $macro = cf_analytics_macro_category($ir['category']);

                $weights[$rowKey] = $lineGross;
                $grossByRow[$rowKey] = $lineGross;
                $macroByRow[$rowKey] = $macro;

                if ($macro === 'drinks') {
                    $drinksGross += $lineGross;
                    $drinksUnits += $qty;
                } else {
                    $snacksGross += $lineGross;
                    $snacksUnits += $qty;
                }
            }

            $allocNetByRow = cf_analytics_allocate_cents($txTotalCents, $weights);
            $allocDiscByRow = cf_analytics_allocate_cents($txDiscountCents, $weights);

            // Macro summary accumulators (within active payment filter)
            if ($drinksUnits > 0) {
                $macroSummary['drinks']['orders']++;
            }
            if ($snacksUnits > 0) {
                $macroSummary['snacks']['orders']++;
            }

            $txScopedNet = 0;
            $txScopedGross = 0;
            $txScopedUnits = 0;
            $txScopedDisc = 0;
            $txHasScopedCategory = false;
            $txSeenProducts = [];

            foreach ($txItems as $idx => $ir) {
                $rowKey = (string) ($ir['item_row_id'] ?? $idx);
                $macro = $macroByRow[$rowKey];
                $qty = max(0, (int) $ir['quantity']);
                $lineNet = $allocNetByRow[$rowKey] ?? 0;
                $lineGross = $grossByRow[$rowKey] ?? 0;
                $lineDisc = $allocDiscByRow[$rowKey] ?? 0;

                if ($macro === 'drinks') {
                    $macroSummary['drinks']['units'] += $qty;
                    $macroSummary['drinks']['net_cents'] += $lineNet;
                    $macroSummary['drinks']['gross_cents'] += $lineGross;
                } else {
                    $macroSummary['snacks']['units'] += $qty;
                    $macroSummary['snacks']['net_cents'] += $lineNet;
                    $macroSummary['snacks']['gross_cents'] += $lineGross;
                }

                if ($categoryFilter !== 'all' && $macro !== $categoryFilter) {
                    continue;
                }

                $txHasScopedCategory = true;
                $txScopedNet += $lineNet;
                $txScopedGross += $lineGross;
                $txScopedUnits += $qty;
                $txScopedDisc += $lineDisc;

                $pid = (int) $ir['product_id'];
                $pName = (string) $ir['product_name'];
                $pCat = (string) $ir['category'];
                $pKey = $pid > 0 ? ('id:' . $pid) : ('name:' . strtolower($pName));

                if (!isset($productAgg[$pKey])) {
                    $productAgg[$pKey] = [
                        'product_id'      => $pid > 0 ? $pid : null,
                        'name'            => $pName,
                        'category'        => $pCat,
                        'macro_category'  => $macro,
                        'units'           => 0,
                        'net_cents'       => 0,
                        'gross_cents'     => 0,
                        'distinct_orders' => 0,
                    ];
                }
                $productAgg[$pKey]['units'] += $qty;
                $productAgg[$pKey]['net_cents'] += $lineNet;
                $productAgg[$pKey]['gross_cents'] += $lineGross;
                if (!isset($txSeenProducts[$pKey])) {
                    $txSeenProducts[$pKey] = true;
                    $productAgg[$pKey]['distinct_orders']++;
                }

                // Sub-category totals
                if (!isset($subCategoryAgg[$pCat])) {
                    $subCategoryAgg[$pCat] = [
                        'category'       => $pCat,
                        'macro_category' => $macro,
                        'qty'            => 0,
                        'net_cents'      => 0,
                        'gross_cents'    => 0,
                    ];
                }
                $subCategoryAgg[$pCat]['qty'] += $qty;
                $subCategoryAgg[$pCat]['net_cents'] += $lineNet;
                $subCategoryAgg[$pCat]['gross_cents'] += $lineGross;

                // Size-level variant breakdown (preserved for legacy product_performance)
                $szCode = (string) $ir['size_code'];
                $szLabel = (string) $ir['size_label'];
                $szOz = (int) $ir['size_oz'];
                $vKey = $pKey . '|' . $szCode . '|' . $szLabel . '|' . $szOz;
                if (!isset($variantAgg[$vKey])) {
                    $variantAgg[$vKey] = [
                        'name'           => $pName,
                        'category'       => $pCat,
                        'macro_category' => $macro,
                        'size_code'      => $szCode,
                        'size_label'     => $szLabel,
                        'size_oz'        => $szOz,
                        'qty'            => 0,
                        'gross_cents'    => 0,
                        'net_cents'      => 0,
                        'unit_price_sum' => 0.0,
                        'row_count'      => 0,
                    ];
                }
                $variantAgg[$vKey]['qty'] += $qty;
                $variantAgg[$vKey]['gross_cents'] += $lineGross;
                $variantAgg[$vKey]['net_cents'] += $lineNet;
                $variantAgg[$vKey]['unit_price_sum'] += (float) $ir['unit_price'];
                $variantAgg[$vKey]['row_count']++;
            }

            if (!$txHasScopedCategory) {
                continue;
            }
        }

        // Order qualifies in active payment + category scope
        $scopedOrders++;
        $scopedUnits += $txScopedUnits;
        $scopedNetCents += $txScopedNet;
        $scopedGrossCents += $txScopedGross;
        $scopedDiscountCents += $txScopedDisc;

        $pm = $meta['pm_key'];
        $scopedPayCents[$pm] += $txScopedNet;

        if ($meta['is_mock']) {
            $scopedMockOrders++;
            $scopedMockCents += $txScopedNet;
        } else {
            $scopedRealOrders++;
            $scopedRealCents += $txScopedNet;
        }

        $bKey = $meta['bucket_key'];
        $dKey = $meta['day_key'];
        $hKey = $meta['hour_num'];
        $mKey = $meta['month_key'];

        $scopedDaysSet[$dKey] = true;
        $scopedMonthsSet[$mKey] = true;

        $addBucket = static function (array &$targetMap, int|string $k) use ($initBucket, $txScopedUnits, $txScopedNet, $pm): void {
            if (!isset($targetMap[$k])) {
                $targetMap[$k] = $initBucket();
            }
            $targetMap[$k]['orders']++;
            $targetMap[$k]['units'] += $txScopedUnits;
            $targetMap[$k]['net_cents'] += $txScopedNet;
            if ($pm === 'cash') {
                $targetMap[$k]['cash_cents'] += $txScopedNet;
            } elseif ($pm === 'gcash') {
                $targetMap[$k]['gcash_cents'] += $txScopedNet;
            } else {
                $targetMap[$k]['other_cents'] += $txScopedNet;
            }
        };

        $addBucket($bucketStats, $bKey);
        $addBucket($dayStats, $dKey);
        $addBucket($hourStats, $hKey);
        $addBucket($monthStats, $mKey);
    }

    // Sort products deterministically: units DESC, revenue(net) DESC, name ASC, product_id ASC
    $productsList = array_values($productAgg);
    usort($productsList, static function (array $a, array $b): int {
        $c = $b['units'] <=> $a['units'];
        if ($c !== 0) return $c;
        $c = $b['net_cents'] <=> $a['net_cents'];
        if ($c !== 0) return $c;
        $c = strcmp((string) $a['name'], (string) $b['name']);
        if ($c !== 0) return $c;
        return ((int) ($a['product_id'] ?? 0)) <=> ((int) ($b['product_id'] ?? 0));
    });

    $totalProdUnits = max(0, array_sum(array_column($productsList, 'units')));
    $totalProdNetCents = max(0, array_sum(array_column($productsList, 'net_cents')));

    $formattedProducts = [];
    foreach ($productsList as $idx => $pr) {
        $netRev = round($pr['net_cents'] / 100.0, 2);
        $grossRev = round($pr['gross_cents'] / 100.0, 2);
        $formattedProducts[] = [
            'rank'              => $idx + 1,
            'product_id'        => $pr['product_id'],
            'name'              => $pr['name'],
            'category'          => $pr['category'],
            'macro_category'    => $pr['macro_category'],
            'units'             => $pr['units'],
            'revenue'           => $netRev,
            'gross_revenue'     => $grossRev,
            'distinct_orders'   => $pr['distinct_orders'],
            'share_units_pct'   => $totalProdUnits > 0 ? round(($pr['units'] / $totalProdUnits) * 100.0, 2) : 0.0,
            'share_revenue_pct' => $totalProdNetCents > 0 ? round(($pr['net_cents'] / $totalProdNetCents) * 100.0, 2) : 0.0,
            'revenue_basis'     => 'allocated_transaction_net',
        ];
    }

    $subCats = array_values($subCategoryAgg);
    usort($subCats, static fn($a, $b): int => $b['net_cents'] <=> $a['net_cents']);

    $variants = array_values($variantAgg);
    usort($variants, static function (array $a, array $b): int {
        $c = $b['qty'] <=> $a['qty'];
        if ($c !== 0) return $c;
        $c = $b['gross_cents'] <=> $a['gross_cents'];
        if ($c !== 0) return $c;
        return strcmp((string) $a['name'], (string) $b['name']);
    });

    return [
        'unfiltered_total_orders'  => $unfilteredTotalOrders,
        'unfiltered_bucket_orders' => $unfilteredBucketOrders,
        'unfiltered_days_set'      => $unfilteredDaysSet,
        'status_counts'            => $statusCounts,
        'orders'                   => $scopedOrders,
        'units'                    => $scopedUnits,
        'revenue_cents'            => $scopedNetCents,
        'revenue'                  => round($scopedNetCents / 100.0, 2),
        'gross_revenue'            => round($scopedGrossCents / 100.0, 2),
        'discount'                 => round($scopedDiscountCents / 100.0, 2),
        'cash'                     => round($scopedPayCents['cash'] / 100.0, 2),
        'gcash'                    => round($scopedPayCents['gcash'] / 100.0, 2),
        'other_payment'            => round($scopedPayCents['other_payment'] / 100.0, 2),
        'real_orders'              => $scopedRealOrders,
        'mock_orders'              => $scopedMockOrders,
        'real_total'               => round($scopedRealCents / 100.0, 2),
        'mock_total'               => round($scopedMockCents / 100.0, 2),
        'operating_days'           => count($scopedDaysSet),
        'unfiltered_operating_days'=> count($unfilteredDaysSet),
        'macro_summary'            => $macroSummary,
        'bucket_stats'             => $bucketStats,
        'day_stats'                => $dayStats,
        'hour_stats'               => $hourStats,
        'month_stats'              => $monthStats,
        'products'                 => $formattedProducts,
        'sub_categories'           => $subCats,
        'variants'                 => $variants,
    ];
}

/**
 * Construct ordered calendar series and analytics_v2 block for api/report.php.
 */
function cf_report_build_analytics_v2(
    PDO $pdo,
    array $ctx,
    array $scan
): array {
    $tz = cf_analytics_tz();
    /** @var DateTimeImmutable $dtStart */
    $dtStart = $ctx['dt_start'];
    /** @var DateTimeImmutable $dtEndUser */
    $dtEndUser = $ctx['dt_end_user'];
    /** @var DateTimeImmutable $dtEndExcl */
    $dtEndExcl = $ctx['dt_end_excl'];
    /** @var DateTimeImmutable $nowManila */
    $nowManila = $ctx['now_manila'];
    $paymentFilter = $ctx['payment_method'];
    $categoryFilter = $ctx['category'];
    $role = $ctx['role'];
    $mockFilterSql = $ctx['mock_filter_sql'] ?? '';

    $requestedDays = (int) $dtStart->diff($dtEndUser)->days + 1;
    $granularity = cf_analytics_granularity($requestedDays);

    $todayStr = $nowManila->format('Y-m-d');
    $nowHour = (int) $nowManila->format('G');
    $elapsedDays = 0;
    if ($dtStart->format('Y-m-d') <= $todayStr) {
        $elapsedCap = $dtEndUser->format('Y-m-d') <= $todayStr ? $dtEndUser : new DateTimeImmutable($todayStr, $tz);
        $elapsedDays = max(0, (int) $dtStart->diff($elapsedCap)->days + 1);
    }

    // Build chronologically ordered buckets
    $series = [];
    $bucketStats = $scan['bucket_stats'];
    $unfilteredBuckets = $scan['unfiltered_bucket_orders'];

    if ($granularity === 'hourly') {
        $dateStr = $dtStart->format('Y-m-d');
        $dayHasActivity = !empty($scan['unfiltered_days_set'][$dateStr]);
        for ($h = 0; $h < 24; $h++) {
            $bKey = sprintf('%02d:00', $h);
            $label = cf_analytics_hour_label($h);
            if ($dateStr > $todayStr) {
                $status = 'future';
            } elseif ($dateStr === $todayStr) {
                if ($h > $nowHour) {
                    $status = 'future';
                } elseif ($h === $nowHour) {
                    $status = 'partial';
                } else {
                    $status = 'observed';
                }
            } else {
                $status = $dayHasActivity ? 'observed' : 'unobserved';
            }

            $series[] = cf_report_format_series_bucket($bKey, $label, $status, $bucketStats[$bKey] ?? null, ['hour' => $h]);
        }
    } elseif ($granularity === 'daily') {
        $cur = $dtStart;
        while ($cur <= $dtEndUser) {
            $dStr = $cur->format('Y-m-d');
            $hasUnfiltered = ($unfilteredBuckets[$dStr] ?? 0) > 0;
            if ($dStr > $todayStr) {
                $status = 'future';
            } elseif ($dStr === $todayStr) {
                $status = 'partial';
            } else {
                $status = $hasUnfiltered ? 'observed' : 'unobserved';
            }

            $series[] = cf_report_format_series_bucket($dStr, $cur->format('M j'), $status, $bucketStats[$dStr] ?? null);
            $cur = $cur->modify('+1 day');
        }
    } else {
        // Monthly buckets overlapping [dtStart, dtEndUser]
        $curM = DateTimeImmutable::createFromFormat('!Y-m-d', $dtStart->format('Y-m-01'), $tz);
        $endM = DateTimeImmutable::createFromFormat('!Y-m-d', $dtEndUser->format('Y-m-01'), $tz);
        $multiYear = ($dtStart->format('Y') !== $dtEndUser->format('Y'));

        while ($curM <= $endM) {
            $mKey = $curM->format('Y-m');
            $mCalFirst = $curM->format('Y-m-01');
            $mCalLast = $curM->format('Y-m-t');
            $mSliceStart = max($mCalFirst, $dtStart->format('Y-m-d'));
            $mSliceEnd = min($mCalLast, $dtEndUser->format('Y-m-d'));
            $isClipped = ($mSliceStart > $mCalFirst) || ($mSliceEnd < $mCalLast);
            $hasUnfiltered = ($unfilteredBuckets[$mKey] ?? 0) > 0;

            if ($mSliceStart > $todayStr) {
                $status = 'future';
            } elseif (($mSliceStart <= $todayStr && $mSliceEnd >= $todayStr) || $isClipped) {
                $status = 'partial';
            } else {
                $status = $hasUnfiltered ? 'observed' : 'unobserved';
            }

            $label = $multiYear ? $curM->format('M Y') : $curM->format('M');
            $series[] = cf_report_format_series_bucket(
                $mKey,
                $label,
                $status,
                $bucketStats[$mKey] ?? null,
                ['is_clipped' => $isClipped, 'month_name' => $curM->format('F')]
            );
            $curM = $curM->modify('+1 month');
        }
    }

    // Prior equivalent comparison period with matched elapsed duration
    $comparison = cf_report_compute_comparison(
        $pdo,
        $dtStart,
        $dtEndUser,
        $dtEndExcl,
        $nowManila,
        $requestedDays,
        $granularity,
        $paymentFilter,
        $categoryFilter,
        $mockFilterSql,
        $scan
    );

    $orders = (int) $scan['orders'];
    $revenue = (float) $scan['revenue'];
    $units = (int) $scan['units'];
    $aov = $orders > 0 ? round($revenue / $orders, 2) : null;
    $revenueBasis = ($categoryFilter === 'all') ? 'transaction_total' : 'allocated_transaction_net';

    $cash = (float) $scan['cash'];
    $gcash = (float) $scan['gcash'];
    $otherPay = (float) $scan['other_payment'];
    $payDen = $cash + $gcash + $otherPay;
    $payments = [
        'cash'      => $cash,
        'gcash'     => $gcash,
        'other'     => $otherPay,
        'cash_pct'  => $payDen > 0 ? round(($cash / $payDen) * 100.0, 2) : null,
        'gcash_pct' => $payDen > 0 ? round(($gcash / $payDen) * 100.0, 2) : null,
        'other_pct' => $payDen > 0 ? round(($otherPay / $payDen) * 100.0, 2) : null,
    ];

    $coverage = [
        'observed_days'     => (int) $scan['unfiltered_operating_days'],
        'scoped_active_days'=> (int) $scan['operating_days'],
        'elapsed_days'      => $elapsedDays,
        'requested_days'    => $requestedDays,
        'mock_orders'       => (int) $scan['mock_orders'],
        'real_orders'       => (int) $scan['real_orders'],
        'total_orders'      => $orders,
        'dataset_type'      => cf_analytics_dataset_type((int) $scan['real_orders'], (int) $scan['mock_orders']),
    ];

    $kpis = [
        'revenue'               => $revenue,
        'gross_revenue'         => (float) $scan['gross_revenue'],
        'discount'              => (float) $scan['discount'],
        'orders'                => $orders,
        'units'                 => $units,
        'aov'                   => $aov,
        'avg_daily_revenue'     => $scan['operating_days'] > 0 ? round($revenue / $scan['operating_days'], 2) : null,
        'orders_note'           => $categoryFilter !== 'all' ? 'Distinct completed transactions containing the selected category (non-additive across categories).' : 'Distinct completed transactions.',
        'revenue_basis'         => $revenueBasis,
        'product_revenue_basis' => 'allocated_transaction_net',
    ];

    $insights = cf_report_build_insights(
        $kpis,
        $series,
        $scan['products'],
        $payments,
        $comparison,
        $coverage,
        $paymentFilter,
        $categoryFilter,
        $granularity,
        $role
    );

    return [
        'schema_version' => 2,
        'kind'           => 'sales_report',
        'timezone'       => 'Asia/Manila',
        'currency'       => 'PHP',
        'period'         => [
            'start_date'  => $dtStart->format('Y-m-d'),
            'end_date'    => $dtEndUser->format('Y-m-d'),
            'days'        => $requestedDays,
            'granularity' => $granularity,
        ],
        'filters' => [
            'payment_method' => $paymentFilter,
            'category'       => $categoryFilter,
            'include_mock'   => true,
        ],
        'kpis'       => $kpis,
        'series'     => $series,
        'comparison' => $comparison,
        'coverage'   => $coverage,
        'products'   => $scan['products'],
        'payments'   => $payments,
        'insights'   => $insights,
    ];
}

function cf_report_format_series_bucket(
    string $key,
    string $label,
    string $status,
    ?array $stats,
    array $extra = []
): array {
    if ($status === 'future' || $status === 'unobserved') {
        return array_merge([
            'key'           => $key,
            'label'         => $label,
            'revenue'       => null,
            'orders'        => null,
            'units'         => null,
            'aov'           => null,
            'cash'          => null,
            'gcash'         => null,
            'other_payment' => null,
            'cash_pct'      => null,
            'gcash_pct'     => null,
            'other_pct'     => null,
            'status'        => $status,
        ], $extra);
    }

    $orders = (int) ($stats['orders'] ?? 0);
    $units = (int) ($stats['units'] ?? 0);
    $rev = round(((int) ($stats['net_cents'] ?? 0)) / 100.0, 2);
    $cash = round(((int) ($stats['cash_cents'] ?? 0)) / 100.0, 2);
    $gcash = round(((int) ($stats['gcash_cents'] ?? 0)) / 100.0, 2);
    $other = round(((int) ($stats['other_cents'] ?? 0)) / 100.0, 2);
    $paySum = $cash + $gcash + $other;

    return array_merge([
        'key'           => $key,
        'label'         => $label,
        'revenue'       => $rev,
        'orders'        => $orders,
        'units'         => $units,
        'aov'           => $orders > 0 ? round($rev / $orders, 2) : null,
        'cash'          => $cash,
        'gcash'         => $gcash,
        'other_payment' => $other,
        'cash_pct'      => $paySum > 0 ? round(($cash / $paySum) * 100.0, 2) : null,
        'gcash_pct'     => $paySum > 0 ? round(($gcash / $paySum) * 100.0, 2) : null,
        'other_pct'     => $paySum > 0 ? round(($other / $paySum) * 100.0, 2) : null,
        'status'        => $status,
    ], $extra);
}

function cf_report_compute_comparison(
    PDO $pdo,
    DateTimeImmutable $dtStart,
    DateTimeImmutable $dtEndUser,
    DateTimeImmutable $dtEndExcl,
    DateTimeImmutable $nowManila,
    int $requestedDays,
    string $granularity,
    string $paymentFilter,
    string $categoryFilter,
    string $mockFilterSql,
    array $fullScan
): array {
    $todayStr = $nowManila->format('Y-m-d');
    if ($dtStart->format('Y-m-d') > $todayStr) {
        return [
            'type'               => 'previous_equivalent_period',
            'start_date'         => null,
            'end_date'           => null,
            'current_revenue'    => null,
            'current_orders'     => null,
            'revenue'            => null,
            'orders'             => null,
            'revenue_delta_pct'  => null,
            'orders_delta_pct'   => null,
            'comparable'         => false,
            'matched_elapsed'    => false,
            'reason'             => 'Selected period is entirely in the future.',
        ];
    }

    $isElapsedClipped = ($dtEndExcl > $nowManila);
    if ($isElapsedClipped) {
        $elapsedEndDt = $nowManila;
        $currSlice = cf_report_scan_window(
            $pdo,
            $dtStart->format('Y-m-d 00:00:00'),
            $elapsedEndDt->format('Y-m-d H:i:s'),
            $granularity,
            $paymentFilter,
            $categoryFilter,
            $mockFilterSql
        );
        $elapsedInterval = $dtStart->diff($elapsedEndDt);
        $prevStart = $dtStart->modify("-{$requestedDays} days");
        $prevEnd = $prevStart->add($elapsedInterval);
    } else {
        $currSlice = $fullScan;
        $prevStart = $dtStart->modify("-{$requestedDays} days");
        $prevEnd = $dtStart;
    }

    $prevStartStr = $prevStart->format('Y-m-d H:i:s');
    $prevEndStr = $prevEnd->format('Y-m-d H:i:s');
    $prevScan = cf_report_scan_window(
        $pdo,
        $prevStartStr,
        $prevEndStr,
        $granularity,
        $paymentFilter,
        $categoryFilter,
        $mockFilterSql
    );

    $prevEndInclusive = $prevEnd->modify('-1 second')->format('Y-m-d');
    $currRev = (float) $currSlice['revenue'];
    $currOrd = (int) $currSlice['orders'];
    $prevRev = (float) $prevScan['revenue'];
    $prevOrd = (int) $prevScan['orders'];

    if ($prevScan['unfiltered_total_orders'] <= 0) {
        return [
            'type'               => 'previous_equivalent_period',
            'start_date'         => $prevStart->format('Y-m-d'),
            'end_date'           => $prevEndInclusive,
            'current_revenue'    => $currRev,
            'current_orders'     => $currOrd,
            'revenue'            => null,
            'orders'             => null,
            'revenue_delta_pct'  => null,
            'orders_delta_pct'   => null,
            'comparable'         => false,
            'matched_elapsed'    => $isElapsedClipped,
            'reason'             => 'No recorded prior-period baseline in this window.',
        ];
    }

    $revDelta = cf_analytics_growth_pct($currRev, $prevRev);
    $ordDelta = cf_analytics_growth_pct((float) $currOrd, (float) $prevOrd);
    $reason = ($revDelta === null || $ordDelta === null)
        ? 'Prior comparable period recorded zero sales in the active filter scope, so percentage growth is unavailable.'
        : null;

    return [
        'type'               => 'previous_equivalent_period',
        'start_date'         => $prevStart->format('Y-m-d'),
        'end_date'           => $prevEndInclusive,
        'current_revenue'    => $currRev,
        'current_orders'     => $currOrd,
        'revenue'            => $prevRev,
        'orders'             => $prevOrd,
        'revenue_delta_pct'  => $revDelta,
        'orders_delta_pct'   => $ordDelta,
        'comparable'         => true,
        'matched_elapsed'    => $isElapsedClipped,
        'reason'             => $reason,
    ];
}

function cf_report_build_insights(
    array $kpis,
    array $series,
    array $products,
    array $payments,
    array $comparison,
    array $coverage,
    string $paymentFilter,
    string $categoryFilter,
    string $granularity,
    string $role
): array {
    $isManager = ($role === 'manager');
    $insights = [];

    // 1. Period Comparison Insight
    if (!empty($comparison['comparable']) && $comparison['revenue_delta_pct'] !== null) {
        $pct = (float) $comparison['revenue_delta_pct'];
        $ordPct = $comparison['orders_delta_pct'];
        $dir = $pct >= 0 ? 'up' : 'down';
        $sev = $pct >= 5 ? 'positive' : ($pct <= -5 ? 'warning' : 'info');
        $elapsedNote = !empty($comparison['matched_elapsed']) ? ' (matched elapsed window)' : '';
        $msg = $isManager
            ? sprintf(
                'Scoped revenue is %s %.2f%% (%s₱%s -> ₱%s) and completed orders moved %s vs %s to %s%s.',
                $dir,
                abs($pct),
                $comparison['revenue'] !== null ? '' : '',
                number_format((float) $comparison['revenue'], 2),
                number_format((float) $comparison['current_revenue'], 2),
                $ordPct !== null ? (($ordPct >= 0 ? '+' : '') . $ordPct . '%') : 'N/A',
                $comparison['start_date'],
                $comparison['end_date'],
                $elapsedNote
            )
            : sprintf(
                'Shift pace is %s %.1f%% compared with %s to %s%s.',
                $dir,
                abs($pct),
                $comparison['start_date'],
                $comparison['end_date'],
                $elapsedNote
            );
        $insights[] = cf_analytics_insight(
            'period_comparison',
            'comparison',
            $sev,
            true,
            'Prior-Period Comparison',
            $msg,
            [
                'revenue_delta_pct' => $pct,
                'orders_delta_pct'  => $ordPct,
                'prior_revenue'     => $comparison['revenue'],
                'prior_orders'      => $comparison['orders'],
                'matched_elapsed'   => $comparison['matched_elapsed'],
            ]
        );
    } else {
        $insights[] = cf_analytics_insight(
            'period_comparison',
            'comparison',
            'muted',
            false,
            'Prior-Period Comparison',
            $comparison['reason'] ?? 'Prior comparable baseline is unavailable.',
            ['matched_elapsed' => $comparison['matched_elapsed'] ?? false],
            $comparison['reason'] ?? 'No comparable baseline'
        );
    }

    // 2. Peak & Trough Eligible Observed Buckets + Peak Concentration
    $eligiblePeak = array_values(array_filter(
        $series,
        static fn($b): bool => in_array($b['status'], ['observed', 'partial'], true) && $b['revenue'] !== null
    ));
    $eligibleCompleted = array_values(array_filter(
        $series,
        static fn($b): bool => $b['status'] === 'observed' && $b['revenue'] !== null
    ));

    if (!empty($eligiblePeak)) {
        usort($eligiblePeak, static fn($a, $b): int => ($b['revenue'] <=> $a['revenue']) ?: strcmp((string) $a['key'], (string) $b['key']));
        $peak = $eligiblePeak[0];
        $totRev = (float) ($kpis['revenue'] ?? 0.0);
        $concPct = $totRev > 0 ? round(((float) $peak['revenue'] / $totRev) * 100.0, 1) : 0.0;

        $trough = null;
        if (count($eligibleCompleted) >= 2) {
            usort($eligibleCompleted, static fn($a, $b): int => ($a['revenue'] <=> $b['revenue']) ?: strcmp((string) $a['key'], (string) $b['key']));
            $trough = $eligibleCompleted[0];
        }

        $unitNoun = $granularity === 'hourly' ? 'hour' : ($granularity === 'monthly' ? 'month' : 'day');
        $msg = sprintf(
            'Peak %s was %s at ₱%s across %d %s (%.1f%% of scoped revenue).',
            $unitNoun,
            $peak['label'],
            number_format((float) $peak['revenue'], 2),
            (int) $peak['orders'],
            ((int) $peak['orders'] === 1 ? 'order' : 'orders'),
            $concPct
        );
        if ($trough !== null && $trough['key'] !== $peak['key']) {
            $msg .= sprintf(
                ' Lowest completed %s was %s at ₱%s (%d %s).',
                $unitNoun,
                $trough['label'],
                number_format((float) $trough['revenue'], 2),
                (int) $trough['orders'],
                ((int) $trough['orders'] === 1 ? 'order' : 'orders')
            );
        }

        $insights[] = cf_analytics_insight(
            'peak_and_trough',
            'distribution',
            'info',
            true,
            $isManager ? 'Peak Concentration & Velocity' : 'Peak Shift Window',
            $msg,
            [
                'peak_key'               => $peak['key'],
                'peak_label'             => $peak['label'],
                'peak_revenue'           => $peak['revenue'],
                'peak_orders'            => $peak['orders'],
                'peak_concentration_pct' => $concPct,
                'trough_key'             => $trough['key'] ?? null,
                'trough_label'           => $trough['label'] ?? null,
                'trough_revenue'         => $trough['revenue'] ?? null,
            ]
        );
    } else {
        $insights[] = cf_analytics_insight(
            'peak_and_trough',
            'distribution',
            'muted',
            false,
            'Peak & Trough',
            'No completed sales buckets recorded in the active scope yet.',
            [],
            'No observed sales in scope'
        );
    }

    // 3. AOV Insight
    if ($kpis['aov'] !== null && $kpis['orders'] > 0) {
        $insights[] = cf_analytics_insight(
            'aov_metric',
            'kpi',
            'info',
            true,
            'Basket Size (AOV)',
            $isManager
                ? sprintf('Average order value is ₱%s across %d qualifying transactions (%d units sold).', number_format((float) $kpis['aov'], 2), $kpis['orders'], $kpis['units'])
                : sprintf('Current ticket average is ₱%s across %d completed orders.', number_format((float) $kpis['aov'], 2), $kpis['orders']),
            ['aov' => $kpis['aov'], 'orders' => $kpis['orders'], 'units' => $kpis['units']]
        );
    } else {
        $insights[] = cf_analytics_insight(
            'aov_metric',
            'kpi',
            'muted',
            false,
            'Basket Size (AOV)',
            'Average order value is unavailable because there are zero completed orders in this filter scope.',
            ['aov' => null, 'orders' => 0],
            'Zero completed orders'
        );
    }

    // 4. Top-Three SKU Share (Full Un-truncated Scoped Denominator)
    $totUnits = array_sum(array_column($products, 'units'));
    if (!empty($products) && $totUnits > 0) {
        $top3 = array_slice($products, 0, 3);
        $top3Units = array_sum(array_column($top3, 'units'));
        $top3Rev = array_sum(array_column($top3, 'revenue'));
        $totRev = max(0.0, array_sum(array_column($products, 'revenue')));
        $top3UnitPct = round(($top3Units / $totUnits) * 100.0, 1);
        $top3RevPct = $totRev > 0 ? round(($top3Rev / $totRev) * 100.0, 1) : 0.0;
        $names = implode(', ', array_map(static fn($x) => $x['name'], $top3));

        $insights[] = cf_analytics_insight(
            'top_three_sku',
            'product_mix',
            'info',
            true,
            $isManager ? 'Top-3 SKU Concentration' : 'Key Prep Items',
            sprintf(
                'Top %d %s (%s) account for %.1f%% of all %d units sold (%.1f%% of item revenue).',
                count($top3),
                count($top3) === 1 ? 'item' : 'items',
                $names,
                $top3UnitPct,
                $totUnits,
                $top3RevPct
            ),
            [
                'top3_units'       => $top3Units,
                'total_units'      => $totUnits,
                'top3_unit_pct'    => $top3UnitPct,
                'top3_revenue'     => round($top3Rev, 2),
                'top3_revenue_pct' => $top3RevPct,
            ]
        );
    } else {
        $insights[] = cf_analytics_insight(
            'top_three_sku',
            'product_mix',
            'muted',
            false,
            'Product Concentration',
            'No item sales found in this filter scope.',
            [],
            'No matching product sales'
        );
    }

    // 5. Payment Share Notice
    $payDen = ($payments['cash'] ?? 0) + ($payments['gcash'] ?? 0) + ($payments['other'] ?? 0);
    if ($payDen > 0) {
        if ($paymentFilter !== 'all') {
            $chLabel = $paymentFilter === 'cash' ? 'Cash' : 'GCash';
            $insights[] = cf_analytics_insight(
                'payment_mix',
                'payment',
                'info',
                true,
                'Payment Filter Active',
                sprintf('Showing %s transactions only: ₱%s across %d orders.', $chLabel, number_format($payDen, 2), $kpis['orders']),
                $payments
            );
        } else {
            $insights[] = cf_analytics_insight(
                'payment_mix',
                'payment',
                'info',
                true,
                'Tender Split',
                sprintf(
                    'Cash represents %.1f%% (₱%s) and GCash represents %.1f%% (₱%s)%s.',
                    (float) ($payments['cash_pct'] ?? 0.0),
                    number_format((float) $payments['cash'], 2),
                    (float) ($payments['gcash_pct'] ?? 0.0),
                    number_format((float) $payments['gcash'], 2),
                    ($payments['other'] > 0) ? sprintf(', with ₱%s in other tenders (%.1f%%)', number_format((float) $payments['other'], 2), (float) ($payments['other_pct'] ?? 0.0)) : ''
                ),
                $payments
            );
        }
    } else {
        $insights[] = cf_analytics_insight(
            'payment_mix',
            'payment',
            'muted',
            false,
            'Tender Split',
            'No payment amounts recorded in this scope.',
            $payments,
            'Zero payment total'
        );
    }

    // 6. Dataset Provenance & Coverage
    $dsType = (string) ($coverage['dataset_type'] ?? 'empty');
    $covMsg = sprintf(
        'Observed activity on %d of %d requested calendar %s (%d real, %d simulated/mock completed orders; dataset: %s).',
        $coverage['observed_days'],
        $coverage['requested_days'],
        $coverage['requested_days'] === 1 ? 'day' : 'days',
        $coverage['real_orders'],
        $coverage['mock_orders'],
        strtoupper($dsType)
    );
    if ($categoryFilter !== 'all') {
        $covMsg .= ' Category revenue uses proportional net allocation after order discounts.';
    }
    $insights[] = cf_analytics_insight(
        'coverage_notice',
        'coverage',
        $dsType === 'empty' ? 'muted' : 'info',
        true,
        'Data Coverage & Scope',
        $covMsg,
        $coverage,
        null,
        'descriptive'
    );

    // 7. Prescriptive Operational Recommendation (strictly tied to observed scope)
    if ($kpis['orders'] > 0 && !empty($products)) {
        $topNames = implode(', ', array_map(static fn($x) => $x['name'], array_slice($products, 0, min(3, count($products)))));
        $peakCue = !empty($eligiblePeak) ? (' around ' . $eligiblePeak[0]['label']) : '';
        $tenderCue = ((float) ($payments['gcash_pct'] ?? 0.0) >= 30.0)
            ? ' Keep GCash QR display and 10-digit ref verification ready.'
            : '';
        $actionMsg = $isManager
            ? sprintf('Prioritize stock replenishment and prep capacity for %s%s.%s', $topNames, $peakCue, $tenderCue)
            : sprintf('Keep pre-batch ingredients stocked for %s%s.%s', $topNames, $peakCue, $tenderCue);
        $insights[] = cf_analytics_insight(
            'prescriptive_action',
            'prescriptive',
            'positive',
            true,
            $isManager ? 'Recommended Inventory & Prep Focus' : 'Shift Prep Recommendation',
            $actionMsg,
            ['top_skus' => array_map(static fn($x) => $x['name'], array_slice($products, 0, 3))],
            null,
            'prescriptive'
        );
    } else {
        $insights[] = cf_analytics_insight(
            'prescriptive_action',
            'prescriptive',
            'muted',
            false,
            'Operational Recommendation',
            'No completed sales in the current filter scope to guide prep or stocking actions.',
            [],
            'Zero observed sales in scope',
            'prescriptive'
        );
    }

    return $insights;
}
