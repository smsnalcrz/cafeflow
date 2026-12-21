<?php
/**
 * tools/extend_mock_data.php
 * =============================================================================
 * Safe, Idempotent Additive Synthetic Data Extender (2026-12-13 .. Today Manila)
 * -----------------------------------------------------------------------------
 * Appends realistic mock CafeFlow POS records (`is_mock = 1`) strictly for
 * unseeded dates from --from (default 2026-12-13) through --through (default
 * live Asia/Manila today), up to the current Manila timestamp on today.
 *
 * Non-negotiable safeguards:
 *   - NEVER modifies or deletes `is_mock = 0` rows or any date < 2026-12-13.
 *   - NEVER alters `inventory.current_stock`, `menu_products`, `users`, or `audit_logs`.
 *   - Idempotent: skips any date that already contains `is_mock = 1` transactions.
 *   - Starts synthetic PKs strictly above local MAX and remote safe floors.
 *   - Optionally writes idempotent PostgreSQL SQL to --sql-out=PATH.
 * =============================================================================
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI execution only.\n");
}

require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/recipe_engine.php';

$tz = new DateTimeZone('Asia/Manila');
$nowManila = new DateTimeImmutable('now', $tz);
$todayManila = $nowManila->format('Y-m-d');

$opts = getopt('', ['from::', 'through::', 'dry-run', 'sql-out::', 'seed::']);
$isDryRun = isset($opts['dry-run']);
$sqlOutPath = (!empty($opts['sql-out']) && is_string($opts['sql-out'])) ? trim($opts['sql-out']) : null;
$seedValue = isset($opts['seed']) ? max(1, (int) $opts['seed']) : 20261221;

$fromDate = (!empty($opts['from']) && is_string($opts['from'])) ? trim($opts['from']) : '2026-12-13';
$throughDate = (!empty($opts['through']) && is_string($opts['through'])) ? trim($opts['through']) : $todayManila;

foreach (['--from' => $fromDate, '--through' => $throughDate] as $flag => $val) {
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $val, $tz);
    if (!$dt || $dt->format('Y-m-d') !== $val) {
        fwrite(STDERR, "Invalid {$flag} date '{$val}'. Expected YYYY-MM-DD.\n");
        exit(1);
    }
}
if ($fromDate < '2026-12-13') {
    fwrite(STDERR, "Safety guard: --from must be >= 2026-12-13 so historical seed data stays untouched.\n");
    exit(1);
}
if ($throughDate < $fromDate) {
    echo "Nothing to extend: --through ({$throughDate}) precedes --from ({$fromDate}).\n";
    exit(0);
}

$cutoffMaxTs = ($throughDate === $todayManila)
    ? $nowManila->format('Y-m-d H:i:s')
    : ($throughDate . ' 23:59:59');

mt_srand($seedValue);
$pdo = db();

// -----------------------------------------------------------------------------
// 1. Read-Only Live Catalog, Recipes, Inventory, Users, Existing IDs & Mock Dates
// -----------------------------------------------------------------------------
$products = $pdo->query("
    SELECT product_id, name, category, price, has_sizes
      FROM menu_products
     ORDER BY product_id ASC
")->fetchAll(PDO::FETCH_ASSOC);

if (empty($products)) {
    fwrite(STDERR, "Error: No menu_products found in DB.\n");
    exit(1);
}

$sizePriceRows = $pdo->query("
    SELECT product_id, size_code, size_label, size_oz, price
      FROM product_size_prices
     ORDER BY product_id ASC, size_oz ASC
")->fetchAll(PDO::FETCH_ASSOC);

$sizesByProduct = [];
foreach ($sizePriceRows as $sp) {
    $sizesByProduct[(int) $sp['product_id']][] = $sp;
}

$invRows = $pdo->query("
    SELECT item_id, name, unit_measure
      FROM inventory
     WHERE is_active = 1
     ORDER BY item_id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$invByName = [];
foreach ($invRows as $ir) {
    $invByName[strtolower(trim((string) $ir['name']))] = $ir;
}

$userRows = $pdo->query("SELECT user_id, role FROM users WHERE status = 'active' ORDER BY user_id ASC")->fetchAll(PDO::FETCH_ASSOC);
$baristaIds = [];
$managerIds = [];
foreach ($userRows as $ur) {
    if (strtolower((string) $ur['role']) === 'manager') {
        $managerIds[] = (int) $ur['user_id'];
    } else {
        $baristaIds[] = (int) $ur['user_id'];
    }
}
$primaryBaristaId = $baristaIds[0] ?? ($managerIds[0] ?? 1);
$primaryManagerId = $managerIds[0] ?? $primaryBaristaId;

// Already seeded dates (>= fromDate) so script is strictly idempotent
$existingMockDates = [];
$stDates = $pdo->prepare("SELECT DISTINCT DATE(" . db_qi($pdo, 'timestamp') . ") FROM transactions WHERE COALESCE(is_mock, 0) = 1 AND " . db_qi($pdo, 'timestamp') . " >= ?");
$stDates->execute([$fromDate . ' 00:00:00']);
foreach ($stDates->fetchAll(PDO::FETCH_COLUMN) as $d) {
    $existingMockDates[(string) $d] = true;
}

// Existing reference numbers to guarantee zero active-ref collisions
$usedRefs = [];
foreach ($pdo->query("SELECT reference_number FROM transactions WHERE reference_number IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $ref) {
    $usedRefs[(string) $ref] = true;
}

$maxLocalTx = (int) $pdo->query("SELECT COALESCE(MAX(transaction_id), 0) FROM transactions")->fetchColumn();
$maxLocalTi = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) FROM transaction_items")->fetchColumn();
$maxLocalOi = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) FROM order_ingredients")->fetchColumn();
$maxLocalWl = (int) $pdo->query("SELECT COALESCE(MAX(waste_id), 0) FROM waste_log")->fetchColumn();
$maxLocalWs = (int) $pdo->query("SELECT COALESCE(MAX(summary_id), 0) FROM waste_report_summary")->fetchColumn();

// Start strictly above local and remote MAX PKs
$txIdCounter       = max(43001, $maxLocalTx + 501);
$txItemIdCounter   = max(204001, $maxLocalTi + 501);
$orderIngIdCounter = max(313001, $maxLocalOi + 501);
$wasteIdCounter    = max(52001, $maxLocalWl + 501);
$summaryIdCounter  = max(52001, $maxLocalWs + 501);

// -----------------------------------------------------------------------------
// 2. DK Cafe Weighted Demand Helpers
// -----------------------------------------------------------------------------
function extMacroCat(string $cat): string
{
    $c = strtolower(trim($cat));
    if ($c === 'coffee') return 'coffee';
    if ($c === 'milk series') return 'milk_series';
    if ($c === 'milk tea') return 'milk_tea';
    if (str_contains($c, 'fruit tea') || str_contains($c, 'lemonade')) return 'fruit_tea';
    return 'food';
}

function extWeightedKey(array $weights): string|int
{
    $total = (int) array_sum($weights);
    if ($total <= 0) return array_key_first($weights);
    $r = mt_rand(1, $total);
    $acc = 0;
    foreach ($weights as $k => $w) {
        $acc += (int) $w;
        if ($r <= $acc) return $k;
    }
    return array_key_first($weights);
}

$productsByMacro = ['coffee' => [], 'milk_series' => [], 'milk_tea' => [], 'fruit_tea' => [], 'food' => []];
foreach ($products as $p) {
    $productsByMacro[extMacroCat((string) $p['category'])][] = $p;
}

$productWeights = [
    42 => 36, 2 => 24, 41 => 20, 43 => 20, 7 => 14, 4 => 11, 6 => 11,
    31 => 28, 28 => 18, 29 => 15, 36 => 15, 37 => 12, 32 => 12, 30 => 10, 33 => 10, 34 => 10, 35 => 10,
    24 => 30, 22 => 18, 23 => 16, 25 => 14, 26 => 14, 27 => 12,
    21 => 30, 19 => 24, 20 => 20, 18 => 14,
    12 => 20, 45 => 18, 44 => 16, 10 => 14, 13 => 13, 9 => 10, 8 => 9, 11 => 9, 14 => 9, 15 => 9, 16 => 8, 17 => 8, 38 => 10, 39 => 9, 40 => 8,
];

function extPickProduct(array $productsByMacro, array $weights): array
{
    $catWeights = ['coffee' => 44, 'milk_series' => 18, 'milk_tea' => 14, 'fruit_tea' => 12, 'food' => 12];
    $macro = (string) extWeightedKey($catWeights);
    $pool = $productsByMacro[$macro] ?? $productsByMacro['coffee'];
    $wMap = [];
    foreach ($pool as $idx => $prod) {
        $wMap[$idx] = $weights[(int) $prod['product_id']] ?? 10;
    }
    return $pool[(int) extWeightedKey($wMap)];
}

function extResolveVariant(array $product, array $sizesByProduct): array
{
    $pid = (int) $product['product_id'];
    $cat = strtolower((string) ($product['category'] ?? ''));
    $sizes = $sizesByProduct[$pid] ?? [];
    if (empty($sizes)) {
        return ['price' => round((float) $product['price'], 2), 'size_code' => null, 'size_label' => null, 'size_oz' => null];
    }
    if (count($sizes) === 1) {
        $only = $sizes[0];
        return ['price' => round((float) $only['price'], 2), 'size_code' => $only['size_code'], 'size_label' => $only['size_label'], 'size_oz' => $only['size_oz'] !== null ? (int) $only['size_oz'] : null];
    }
    if ($cat === 'coffee') {
        $wantHot = (mt_rand(1, 100) <= 38);
        foreach ($sizes as $s) {
            $lbl = strtolower((string) ($s['size_label'] ?? ''));
            if ($wantHot && str_contains($lbl, 'hot')) {
                return ['price' => round((float) $s['price'], 2), 'size_code' => $s['size_code'], 'size_label' => $s['size_label'], 'size_oz' => (int) $s['size_oz']];
            }
            if (!$wantHot && str_contains($lbl, 'cold')) {
                return ['price' => round((float) $s['price'], 2), 'size_code' => $s['size_code'], 'size_label' => $s['size_label'], 'size_oz' => (int) $s['size_oz']];
            }
        }
    }
    $wantGrande = (mt_rand(1, 100) <= 35);
    foreach ($sizes as $s) {
        $oz = (int) ($s['size_oz'] ?? 0);
        if (($wantGrande && $oz === 22) || (!$wantGrande && $oz === 16)) {
            return ['price' => round((float) $s['price'], 2), 'size_code' => $s['size_code'], 'size_label' => $s['size_label'], 'size_oz' => $oz];
        }
    }
    $first = $sizes[0];
    return ['price' => round((float) $first['price'], 2), 'size_code' => $first['size_code'], 'size_label' => $first['size_label'], 'size_oz' => $first['size_oz'] !== null ? (int) $first['size_oz'] : null];
}

$afternoonSlots = [
    ['h' => 13, 'weight' => 10],
    ['h' => 14, 'weight' => 15],
    ['h' => 15, 'weight' => 21],
    ['h' => 16, 'weight' => 23],
    ['h' => 17, 'weight' => 22],
    ['h' => 18, 'weight' => 17],
    ['h' => 19, 'weight' => 14],
    ['h' => 20, 'weight' => 8],
];

function extPickTimestamp(string $dateStr, array $slots, string $maxTs): ?string
{
    $wMap = [];
    foreach ($slots as $idx => $s) $wMap[$idx] = $s['weight'];
    $picked = $slots[(int) extWeightedKey($wMap)];
    $ts = sprintf('%s %02d:%02d:%02d', $dateStr, $picked['h'], mt_rand(2, 57), mt_rand(3, 56));
    if ($ts > $maxTs) {
        $maxDt = strtotime($maxTs);
        $openDt = strtotime("{$dateStr} 13:00:00");
        if ($maxDt <= $openDt) return null;
        $ts = date('Y-m-d H:i:s', mt_rand($openDt, $maxDt));
    }
    return $ts;
}

function extSqlLit(mixed $v): string
{
    if ($v === null) return 'NULL';
    if (is_int($v) || is_float($v)) return (string) $v;
    return "'" . str_replace("'", "''", (string) $v) . "'";
}

// -----------------------------------------------------------------------------
// 3. Build Transactions, Items, Order Ingredients & Waste Logs per Unseeded Date
// -----------------------------------------------------------------------------
$manualWasteScenarios = [
    ['item' => 'Arla full cream milk',     'unit' => 'ml',  'amount' => 250.0, 'reason' => '[Mock] Spoilage: opened milk carton past refrigerator hold window'],
    ['item' => 'Beans (Robusta, Arabica)', 'unit' => 'g',   'amount' => 36.0,  'reason' => '[Mock] Grinder calibration purge during dial-in check'],
    ['item' => 'Matcha powder',            'unit' => 'g',   'amount' => 20.0,  'reason' => '[Mock] Preparation error: clumped whisk batch discarded'],
    ['item' => '16oz cup',                 'unit' => 'pcs', 'amount' => 2.0,   'reason' => '[Mock] Damaged packaging: cracked cup rims discovered in sleeve'],
    ['item' => 'Croissant',                'unit' => 'pcs', 'amount' => 1.0,   'reason' => '[Mock] Preparation error: over-toasted pastry batch discarded'],
];
$prePrepCancelReasons = [
    'Customer changed mind before drink preparation started',
    'Duplicate POS ticket voided before barista brewing',
];
$postPrepCancelReasons = [
    'Wrong milk/drink size brewed during peak wave',
    'Spilled prepared beverage before counter handoff',
];

$newTx = [];
$newTi = [];
$newOi = [];
$newWl = [];
$seededDates = [];

$cur = new DateTimeImmutable($fromDate, $tz);
$end = new DateTimeImmutable($throughDate, $tz);

while ($cur <= $end) {
    $dateStr = $cur->format('Y-m-d');
    $cur = $cur->modify('+1 day');

    if (isset($existingMockDates[$dateStr])) {
        echo "  [SKIP] {$dateStr} already has is_mock=1 records.\n";
        continue;
    }

    $dt = new DateTimeImmutable($dateStr, $tz);
    $dow = (int) $dt->format('N'); // 1=Mon..7=Sun
    $dom = (int) $dt->format('j');

    // Realistic December DK Cafe daily demand (baseline ~6-7 weekday, ~10-16 Fri-Sun, payday bump 15th/30th)
    $baseOrders = match ($dow) {
        6 => mt_rand(13, 17), // Sat
        7 => mt_rand(11, 15), // Sun
        5 => mt_rand(10, 13), // Fri
        4 => mt_rand(7, 10),  // Thu
        3 => mt_rand(6, 9),   // Wed
        2 => mt_rand(6, 8),   // Tue
        default => mt_rand(5, 8), // Mon
    };
    if (in_array($dom, [15, 16, 29, 30, 31], true)) {
        $baseOrders = (int) round($baseOrders * 1.20);
    }

    $seededDates[] = $dateStr;
    $dateOrderCount = 0;

    for ($o = 0; $o < $baseOrders; $o++) {
        $ts = extPickTimestamp($dateStr, $afternoonSlots, $cutoffMaxTs);
        if ($ts === null) continue;

        $bRoll = mt_rand(1, 100);
        $numItems = ($dow >= 5)
            ? (($bRoll > 96) ? 4 : (($bRoll > 88) ? 3 : (($bRoll > 65) ? 2 : 1)))
            : (($bRoll > 98) ? 4 : (($bRoll > 94) ? 3 : (($bRoll > 74) ? 2 : 1)));

        $orderItems = [];
        $subtotal = 0.0;
        for ($it = 0; $it < $numItems; $it++) {
            $prod = extPickProduct($productsByMacro, $productWeights);
            $var = extResolveVariant($prod, $sizesByProduct);
            $qty = (mt_rand(1, 100) <= 98) ? 1 : 2;
            $orderItems[] = [
                'id'           => $txItemIdCounter++,
                'product_id'   => (int) $prod['product_id'],
                'product_name' => (string) $prod['name'],
                'base_name'    => (string) $prod['name'],
                'category'     => (string) $prod['category'],
                'quantity'     => $qty,
                'unit_price'   => $var['price'],
                'size_code'    => $var['size_code'],
                'size_label'   => $var['size_label'],
                'size_oz'      => $var['size_oz'],
            ];
            $subtotal += ($var['price'] * $qty);
        }
        $subtotal = round($subtotal, 2);
        $txId = $txIdCounter++;

        $discountType = 'none';
        $discountRate = 0.0;
        $discount = 0.0;
        $discountIdNo = null;
        $discountReason = null;
        $dRoll = mt_rand(1, 100);
        if ($dRoll <= 3) {
            $discountType = 'senior_pwd';
            $discountRate = 20.0;
            $discount = round($subtotal * 0.20, 2);
            $discountIdNo = 'DEMO-PWD-SR-' . $txId;
            $discountReason = 'Synthetic 20% Senior/PWD discount simulation';
        } elseif ($dRoll === 4) {
            $discountType = 'custom_percent';
            $discountRate = 10.0;
            $discount = round($subtotal * 0.10, 2);
            $discountReason = 'Synthetic store promo 10%';
        }
        $total = round(max(0.0, $subtotal - $discount), 2);

        $isGcash = (mt_rand(1, 100) <= 26);
        $paymentMethod = $isGcash ? 'GCash' : 'Cash';
        if ($isGcash) {
            $amountPaid = $total;
            $changeDue = 0.0;
            do {
                // Strictly unique 10-digit numeric GCash reference
                $refNumber = '95' . str_pad((string) ($txId % 100000), 5, '0', STR_PAD_LEFT) . str_pad((string) mt_rand(100, 999), 3, '0', STR_PAD_LEFT);
            } while (isset($usedRefs[$refNumber]));
            $usedRefs[$refNumber] = true;
        } else {
            if ($total <= 100.0) $amountPaid = 100.0;
            elseif ($total <= 200.0) $amountPaid = (mt_rand(1, 100) <= 75) ? 200.0 : 500.0;
            elseif ($total <= 500.0) $amountPaid = 500.0;
            else $amountPaid = ceil($total / 500.0) * 500.0;
            $changeDue = round($amountPaid - $total, 2);
            $refNumber = null;
        }

        $cashierId = (mt_rand(1, 100) <= 85) ? $primaryBaristaId : $primaryManagerId;
        $isCancelled = (mt_rand(1, 1000) <= 28);
        $status = $isCancelled ? 'Cancelled' : 'Completed';
        $cancelledBy = null;
        $cancelledAt = null;
        $cancelReason = null;
        $wasPrepared = true;

        if ($isCancelled) {
            $cancelledBy = $primaryManagerId;
            $cUnix = min(strtotime($ts) + mt_rand(90, 360), strtotime($cutoffMaxTs));
            $cancelledAt = date('Y-m-d H:i:s', max(strtotime($ts), $cUnix));
            $wasPrepared = (mt_rand(1, 100) > 40);
            $cancelReason = '[Mock] ' . ($wasPrepared
                ? $postPrepCancelReasons[array_rand($postPrepCancelReasons)]
                : $prePrepCancelReasons[array_rand($prePrepCancelReasons)]);
        }

        $newTx[] = [
            'transaction_id'       => $txId,
            'cashier_user_id'      => $cashierId,
            'total_amount'         => $total,
            'amount_paid'          => $amountPaid,
            'change_due'           => $changeDue,
            'subtotal'             => $subtotal,
            'tax'                  => 0.00,
            'discount'             => $discount,
            'discount_type'        => $discountType,
            'discount_rate'        => $discountRate,
            'discount_id_no'       => $discountIdNo,
            'discount_reason'      => $discountReason,
            'status'               => $status,
            'cancelled_by_user_id' => $cancelledBy,
            'cancelled_at'         => $cancelledAt,
            'cancellation_reason'  => $cancelReason,
            'payment_method'       => $paymentMethod,
            'reference_number'     => $refNumber,
            'idempotency_key'      => 'mock_dk_ext_' . $txId,
            'stock_deducted'       => (!$isCancelled || $wasPrepared) ? 1 : 0,
            'is_mock'              => 1,
            'timestamp'            => $ts,
        ];
        $dateOrderCount++;

        $aggIng = [];
        foreach ($orderItems as $oi) {
            $oi['transaction_id'] = $txId;
            $newTi[] = $oi;
            if (!$isCancelled || $wasPrepared) {
                $cons = calculate_product_consumption(
                    ['product_id' => $oi['product_id'], 'name' => $oi['base_name'], 'category' => $oi['category']],
                    $oi['size_code'],
                    (int) $oi['quantity'],
                    $pdo,
                    $oi['size_label']
                );
                foreach ($cons as $c) {
                    $iid = (int) $c['item_id'];
                    if (!isset($aggIng[$iid])) {
                        $aggIng[$iid] = ['item_id' => $iid, 'item_name' => (string) $c['name'], 'unit' => (string) $c['unit'], 'amount_used' => 0.0];
                    }
                    $aggIng[$iid]['amount_used'] += (float) $c['amount'];
                }
            }
        }

        foreach ($aggIng as $ing) {
            $amt = round($ing['amount_used'], 2);
            if ($amt <= 0) continue;
            $newOi[] = [
                'id'             => $orderIngIdCounter++,
                'transaction_id' => $txId,
                'item_id'        => $ing['item_id'],
                'item_name'      => $ing['item_name'],
                'unit'           => $ing['unit'],
                'amount_used'    => $amt,
                'created_at'     => $ts,
            ];
            if ($isCancelled && $wasPrepared) {
                $firstOi = $orderItems[0];
                $cCents = estimate_ingredient_cost_cents($ing['item_name'], $ing['unit'], $amt);
                $newWl[] = [
                    'waste_id'           => $wasteIdCounter++,
                    'transaction_id'     => $txId,
                    'product_id'         => $firstOi['product_id'],
                    'product_name'       => $firstOi['product_name'],
                    'size_code'          => $firstOi['size_code'],
                    'size_label'         => $firstOi['size_label'],
                    'quantity'           => (int) $firstOi['quantity'],
                    'item_id'            => $ing['item_id'],
                    'item_name'          => $ing['item_name'],
                    'unit'               => $ing['unit'],
                    'amount_wasted'      => $amt,
                    'cost_cents'         => $cCents,
                    'estimated_cost_php' => round($cCents / 100.0, 2),
                    'wasted_by_user_id'  => $cashierId,
                    'reason'             => $cancelReason,
                    'wasted_at'          => $cancelledAt,
                ];
            }
        }
    }

    // Periodic manual operational waste (~25% of newly seeded days)
    if ($dateOrderCount > 0 && mt_rand(1, 100) <= 25) {
        $mTime = extPickTimestamp($dateStr, $afternoonSlots, $cutoffMaxTs);
        if ($mTime !== null) {
            $sc = $manualWasteScenarios[array_rand($manualWasteScenarios)];
            $invItem = $invByName[strtolower($sc['item'])] ?? ($invRows[0] ?? null);
            if ($invItem) {
                $cCents = estimate_ingredient_cost_cents((string) $invItem['name'], $sc['unit'], (float) $sc['amount']);
                $newWl[] = [
                    'waste_id'           => $wasteIdCounter++,
                    'transaction_id'     => null,
                    'product_id'         => null,
                    'product_name'       => null,
                    'size_code'          => null,
                    'size_label'         => null,
                    'quantity'           => 1,
                    'item_id'            => (int) $invItem['item_id'],
                    'item_name'          => (string) $invItem['name'],
                    'unit'               => $sc['unit'],
                    'amount_wasted'      => (float) $sc['amount'],
                    'cost_cents'         => $cCents,
                    'estimated_cost_php' => round($cCents / 100.0, 2),
                    'wasted_by_user_id'  => $primaryManagerId,
                    'reason'             => $sc['reason'],
                    'wasted_at'          => $mTime,
                ];
            }
        }
    }
}

$compNew = array_filter($newTx, fn($t) => $t['status'] === 'Completed');
$cancNew = array_filter($newTx, fn($t) => $t['status'] === 'Cancelled');
$revNew  = array_sum(array_map(fn($t) => (float) $t['total_amount'], $compNew));

echo "CafeFlow Additive Mock Extender ({$fromDate} .. {$throughDate}, cutoff {$cutoffMaxTs})\n";
echo sprintf("  Unseeded Dates: %d | New Transactions: %d (Completed %d = PHP %.2f, Cancelled %d)\n",
    count($seededDates), count($newTx), count($compNew), $revNew, count($cancNew));
echo sprintf("  New Dependent Rows: items=%d | order_ingredients=%d | waste_log=%d\n",
    count($newTi), count($newOi), count($newWl));

if ($isDryRun || empty($newTx)) {
    echo $isDryRun ? "[DRY-RUN] No database or SQL changes written.\n" : "[NO-OP] All requested dates already contain is_mock=1 data.\n";
    exit(0);
}

// -----------------------------------------------------------------------------
// 4. Commit Additive Rows into Active DB + Rebuild Affected Summary Dates Only
// -----------------------------------------------------------------------------
$summaryRows = [];
try {
    $pdo->beginTransaction();

    $txStmt = $pdo->prepare("
        INSERT INTO transactions (
            transaction_id, cashier_user_id, total_amount, amount_paid, change_due,
            subtotal, tax, discount, discount_type, discount_rate, discount_id_no,
            discount_reason, status, cancelled_by_user_id, cancelled_at, cancellation_reason,
            payment_method, reference_number, idempotency_key, stock_deducted, is_mock, timestamp
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    foreach ($newTx as $t) {
        $txStmt->execute([
            $t['transaction_id'], $t['cashier_user_id'], $t['total_amount'], $t['amount_paid'], $t['change_due'],
            $t['subtotal'], $t['tax'], $t['discount'], $t['discount_type'], $t['discount_rate'], $t['discount_id_no'],
            $t['discount_reason'], $t['status'], $t['cancelled_by_user_id'], $t['cancelled_at'], $t['cancellation_reason'],
            $t['payment_method'], $t['reference_number'], $t['idempotency_key'], $t['stock_deducted'], $t['is_mock'], $t['timestamp'],
        ]);
    }

    $tiStmt = $pdo->prepare("
        INSERT INTO transaction_items (
            id, transaction_id, product_id, product_name, quantity, unit_price, size_code, size_label, size_oz
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    foreach ($newTi as $ti) {
        $tiStmt->execute([
            $ti['id'], $ti['transaction_id'], $ti['product_id'], $ti['product_name'],
            $ti['quantity'], $ti['unit_price'], $ti['size_code'], $ti['size_label'], $ti['size_oz'],
        ]);
    }

    $oiStmt = $pdo->prepare("
        INSERT INTO order_ingredients (id, transaction_id, item_id, item_name, unit, amount_used, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    foreach ($newOi as $oi) {
        $oiStmt->execute([
            $oi['id'], $oi['transaction_id'], $oi['item_id'], $oi['item_name'],
            $oi['unit'], $oi['amount_used'], $oi['created_at'],
        ]);
    }

    $wlStmt = $pdo->prepare("
        INSERT INTO waste_log (
            waste_id, transaction_id, product_id, product_name, size_code, size_label,
            quantity, item_id, item_name, unit, amount_wasted, cost_cents,
            estimated_cost_php, wasted_by_user_id, reason, wasted_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    foreach ($newWl as $wl) {
        $wlStmt->execute([
            $wl['waste_id'], $wl['transaction_id'], $wl['product_id'], $wl['product_name'],
            $wl['size_code'], $wl['size_label'], $wl['quantity'], $wl['item_id'],
            $wl['item_name'], $wl['unit'], $wl['amount_wasted'], $wl['cost_cents'],
            $wl['estimated_cost_php'], $wl['wasted_by_user_id'], $wl['reason'], $wl['wasted_at'],
        ]);
    }

    // Recompute waste_report_summary ONLY for newly seeded dates (preserving any prior rows on same day)
    $ph = implode(',', array_fill(0, count($seededDates), '?'));
    $wlAllForDates = $pdo->prepare("SELECT wasted_at, amount_wasted, cost_cents FROM waste_log WHERE DATE(wasted_at) IN ({$ph})");
    $wlAllForDates->execute($seededDates);
    $wlRows = $wlAllForDates->fetchAll(PDO::FETCH_ASSOC);

    $ctAllForDates = $pdo->prepare("SELECT COALESCE(cancelled_at, " . db_qi($pdo, 'timestamp') . ") AS eff_ts, total_amount FROM transactions WHERE status = 'Cancelled' AND DATE(COALESCE(cancelled_at, " . db_qi($pdo, 'timestamp') . ")) IN ({$ph})");
    $ctAllForDates->execute($seededDates);
    $ctRows = $ctAllForDates->fetchAll(PDO::FETCH_ASSOC);

    $daily = [];
    $hourly = [];
    foreach ($wlRows as $w) {
        $dt = substr((string) $w['wasted_at'], 0, 10);
        $hr = (int) substr((string) $w['wasted_at'], 11, 2);
        $daily[$dt]['events'] = ($daily[$dt]['events'] ?? 0) + 1;
        $daily[$dt]['amount'] = ($daily[$dt]['amount'] ?? 0.0) + (float) $w['amount_wasted'];
        $daily[$dt]['cost_cents'] = ($daily[$dt]['cost_cents'] ?? 0) + (int) $w['cost_cents'];
        $daily[$dt]['income_cents'] = $daily[$dt]['income_cents'] ?? 0;

        $hk = "{$dt}_{$hr}";
        $hourly[$hk]['date'] = $dt;
        $hourly[$hk]['hour'] = $hr;
        $hourly[$hk]['events'] = ($hourly[$hk]['events'] ?? 0) + 1;
        $hourly[$hk]['amount'] = ($hourly[$hk]['amount'] ?? 0.0) + (float) $w['amount_wasted'];
        $hourly[$hk]['cost_cents'] = ($hourly[$hk]['cost_cents'] ?? 0) + (int) $w['cost_cents'];
        $hourly[$hk]['income_cents'] = $hourly[$hk]['income_cents'] ?? 0;
    }
    foreach ($ctRows as $ct) {
        $dt = substr((string) $ct['eff_ts'], 0, 10);
        $hr = (int) substr((string) $ct['eff_ts'], 11, 2);
        $inc = (int) round(((float) $ct['total_amount']) * 100);
        $daily[$dt]['events'] = $daily[$dt]['events'] ?? 0;
        $daily[$dt]['amount'] = $daily[$dt]['amount'] ?? 0.0;
        $daily[$dt]['cost_cents'] = $daily[$dt]['cost_cents'] ?? 0;
        $daily[$dt]['income_cents'] = ($daily[$dt]['income_cents'] ?? 0) + $inc;

        $hk = "{$dt}_{$hr}";
        $hourly[$hk]['date'] = $dt;
        $hourly[$hk]['hour'] = $hr;
        $hourly[$hk]['events'] = $hourly[$hk]['events'] ?? 0;
        $hourly[$hk]['amount'] = $hourly[$hk]['amount'] ?? 0.0;
        $hourly[$hk]['cost_cents'] = $hourly[$hk]['cost_cents'] ?? 0;
        $hourly[$hk]['income_cents'] = ($hourly[$hk]['income_cents'] ?? 0) + $inc;
    }

    foreach ($daily as $dt => $agg) {
        $summaryRows[] = ['summary_id' => $summaryIdCounter++, 'summary_date' => $dt, 'summary_hour' => 255, 'period_type' => 'daily', 'total_events' => $agg['events'], 'total_items_wasted' => round($agg['amount'], 2), 'total_cost_cents' => $agg['cost_cents'], 'total_income_loss_cents' => $agg['income_cents']];
    }
    foreach ($hourly as $agg) {
        $summaryRows[] = ['summary_id' => $summaryIdCounter++, 'summary_date' => $agg['date'], 'summary_hour' => $agg['hour'], 'period_type' => 'hourly', 'total_events' => $agg['events'], 'total_items_wasted' => round($agg['amount'], 2), 'total_cost_cents' => $agg['cost_cents'], 'total_income_loss_cents' => $agg['income_cents']];
    }

    if (!empty($summaryRows)) {
        $isPg = db_is_pgsql($pdo);
        $wsSql = $isPg
            ? "INSERT INTO waste_report_summary (summary_id, summary_date, summary_hour, period_type, total_events, total_items_wasted, total_cost_cents, total_income_loss_cents)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?)
               ON CONFLICT (summary_date, summary_hour, period_type) DO UPDATE SET
                 total_events = EXCLUDED.total_events,
                 total_items_wasted = EXCLUDED.total_items_wasted,
                 total_cost_cents = EXCLUDED.total_cost_cents,
                 total_income_loss_cents = EXCLUDED.total_income_loss_cents"
            : "INSERT INTO waste_report_summary (summary_id, summary_date, summary_hour, period_type, total_events, total_items_wasted, total_cost_cents, total_income_loss_cents, updated_at)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
               ON DUPLICATE KEY UPDATE
                 total_events = VALUES(total_events),
                 total_items_wasted = VALUES(total_items_wasted),
                 total_cost_cents = VALUES(total_cost_cents),
                 total_income_loss_cents = VALUES(total_income_loss_cents),
                 updated_at = NOW()";
        $wsStmt = $pdo->prepare($wsSql);
        foreach ($summaryRows as $ws) {
            $wsStmt->execute([$ws['summary_id'], $ws['summary_date'], $ws['summary_hour'], $ws['period_type'], $ws['total_events'], $ws['total_items_wasted'], $ws['total_cost_cents'], $ws['total_income_loss_cents']]);
        }
    }

    $pdo->commit();
    echo "[SUCCESS] Committed additive mock records to active DB.\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, "Failed committing additive mock records: " . $e->getMessage() . "\n");
    exit(1);
}

// -----------------------------------------------------------------------------
// 5. Optional Idempotent PostgreSQL SQL Export (for Supabase Sync)
// -----------------------------------------------------------------------------
if ($sqlOutPath !== null) {
    $dir = dirname($sqlOutPath);
    if (!is_dir($dir)) mkdir($dir, 0777, true);
    $fp = fopen($sqlOutPath, 'wb');
    if (!$fp) {
        fwrite(STDERR, "Cannot open --sql-out '{$sqlOutPath}' for writing.\n");
        exit(1);
    }
    fwrite($fp, "-- Additive Idempotent PostgreSQL Extension ({$fromDate} .. {$throughDate})\n");
    fwrite($fp, "BEGIN;\n\n");

    foreach (array_chunk($newTx, 150) as $chunk) {
        fwrite($fp, "INSERT INTO transactions (transaction_id, cashier_user_id, total_amount, amount_paid, change_due, subtotal, tax, discount, discount_type, discount_rate, discount_id_no, discount_reason, status, cancelled_by_user_id, cancelled_at, cancellation_reason, payment_method, reference_number, idempotency_key, stock_deducted, is_mock, \"timestamp\") VALUES\n");
        $lines = [];
        foreach ($chunk as $t) {
            $lines[] = '  (' . implode(', ', [
                (int) $t['transaction_id'], (int) $t['cashier_user_id'],
                number_format((float) $t['total_amount'], 2, '.', ''),
                number_format((float) $t['amount_paid'], 2, '.', ''),
                number_format((float) $t['change_due'], 2, '.', ''),
                number_format((float) $t['subtotal'], 2, '.', ''),
                number_format((float) $t['tax'], 2, '.', ''),
                number_format((float) $t['discount'], 2, '.', ''),
                extSqlLit($t['discount_type']),
                number_format((float) $t['discount_rate'], 2, '.', ''),
                extSqlLit($t['discount_id_no']), extSqlLit($t['discount_reason']),
                extSqlLit($t['status']),
                $t['cancelled_by_user_id'] !== null ? (int) $t['cancelled_by_user_id'] : 'NULL',
                extSqlLit($t['cancelled_at']), extSqlLit($t['cancellation_reason']),
                extSqlLit($t['payment_method']), extSqlLit($t['reference_number']),
                extSqlLit($t['idempotency_key']), (int) $t['stock_deducted'], (int) $t['is_mock'], extSqlLit($t['timestamp'])
            ]) . ')';
        }
        fwrite($fp, implode(",\n", $lines) . "\nON CONFLICT (transaction_id) DO NOTHING;\n\n");
    }

    foreach (array_chunk($newTi, 200) as $chunk) {
        fwrite($fp, "INSERT INTO transaction_items (id, transaction_id, product_id, product_name, quantity, unit_price, size_code, size_label, size_oz) VALUES\n");
        $lines = [];
        foreach ($chunk as $ti) {
            $lines[] = '  (' . implode(', ', [
                (int) $ti['id'], (int) $ti['transaction_id'], (int) $ti['product_id'],
                extSqlLit($ti['product_name']), (int) $ti['quantity'],
                number_format((float) $ti['unit_price'], 2, '.', ''),
                extSqlLit($ti['size_code']), extSqlLit($ti['size_label']),
                $ti['size_oz'] !== null ? (int) $ti['size_oz'] : 'NULL'
            ]) . ')';
        }
        fwrite($fp, implode(",\n", $lines) . "\nON CONFLICT (id) DO NOTHING;\n\n");
    }

    foreach (array_chunk($newOi, 250) as $chunk) {
        fwrite($fp, "INSERT INTO order_ingredients (id, transaction_id, item_id, item_name, unit, amount_used, created_at) VALUES\n");
        $lines = [];
        foreach ($chunk as $oi) {
            $lines[] = '  (' . implode(', ', [
                (int) $oi['id'], (int) $oi['transaction_id'], (int) $oi['item_id'],
                extSqlLit($oi['item_name']), extSqlLit($oi['unit']),
                number_format((float) $oi['amount_used'], 2, '.', ''),
                extSqlLit($oi['created_at'])
            ]) . ')';
        }
        fwrite($fp, implode(",\n", $lines) . "\nON CONFLICT (id) DO NOTHING;\n\n");
    }

    if (!empty($newWl)) {
        foreach (array_chunk($newWl, 150) as $chunk) {
            fwrite($fp, "INSERT INTO waste_log (waste_id, transaction_id, product_id, product_name, size_code, size_label, quantity, item_id, item_name, unit, amount_wasted, cost_cents, estimated_cost_php, wasted_by_user_id, reason, wasted_at) VALUES\n");
            $lines = [];
            foreach ($chunk as $wl) {
                $lines[] = '  (' . implode(', ', [
                    (int) $wl['waste_id'],
                    $wl['transaction_id'] !== null ? (int) $wl['transaction_id'] : 'NULL',
                    $wl['product_id'] !== null ? (int) $wl['product_id'] : 'NULL',
                    extSqlLit($wl['product_name']), extSqlLit($wl['size_code']), extSqlLit($wl['size_label']),
                    (int) $wl['quantity'], (int) $wl['item_id'], extSqlLit($wl['item_name']), extSqlLit($wl['unit']),
                    number_format((float) $wl['amount_wasted'], 2, '.', ''),
                    (int) $wl['cost_cents'],
                    number_format((float) $wl['estimated_cost_php'], 2, '.', ''),
                    (int) $wl['wasted_by_user_id'], extSqlLit($wl['reason']), extSqlLit($wl['wasted_at'])
                ]) . ')';
            }
            fwrite($fp, implode(",\n", $lines) . "\nON CONFLICT (waste_id) DO NOTHING;\n\n");
        }
    }

    if (!empty($summaryRows)) {
        fwrite($fp, "INSERT INTO waste_report_summary (summary_id, summary_date, summary_hour, period_type, total_events, total_items_wasted, total_cost_cents, total_income_loss_cents) VALUES\n");
        $lines = [];
        foreach ($summaryRows as $ws) {
            $lines[] = '  (' . implode(', ', [
                (int) $ws['summary_id'], extSqlLit($ws['summary_date']), (int) $ws['summary_hour'],
                extSqlLit($ws['period_type']), (int) $ws['total_events'],
                number_format((float) $ws['total_items_wasted'], 2, '.', ''),
                (int) $ws['total_cost_cents'], (int) $ws['total_income_loss_cents']
            ]) . ')';
        }
        fwrite($fp, implode(",\n", $lines) . "\nON CONFLICT (summary_date, summary_hour, period_type) DO UPDATE SET total_events = EXCLUDED.total_events, total_items_wasted = EXCLUDED.total_items_wasted, total_cost_cents = EXCLUDED.total_cost_cents, total_income_loss_cents = EXCLUDED.total_income_loss_cents;\n\n");
    }

    foreach ([
        ['transactions', 'transaction_id'],
        ['transaction_items', 'id'],
        ['order_ingredients', 'id'],
        ['waste_log', 'waste_id'],
        ['waste_report_summary', 'summary_id'],
    ] as [$tbl, $pk]) {
        fwrite($fp, "SELECT setval(pg_get_serial_sequence('{$tbl}', '{$pk}'), COALESCE((SELECT MAX({$pk}) FROM {$tbl}), 1), true);\n");
    }

    fwrite($fp, "\nCOMMIT;\n");
    fclose($fp);
    echo "[SQL EXPORT] Wrote idempotent PostgreSQL script to {$sqlOutPath}\n";
}
