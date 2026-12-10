<?php
/**
 * database/seed_dk_realistic_data.php
 * =============================================================================
 * DK Cafe Realistic Mock Data Generator & Canonical Re-Seeder (2026 Cutoff)
 * -----------------------------------------------------------------------------
 * Store: DK Cafe (Matabungkay Beach, Lian, Batangas, Philippines)
 * Window: 2026-01-01 00:00:00 .. exclusive end 2026-12-13 00:00:00 (Asia/Manila)
 *
 * Non-negotiable safeguards:
 *   - Strict synthetic tagging: transactions.is_mock = 1, manual waste reason '[Mock] ...'
 *   - Non-colliding synthetic primary keys above all preserved genuine records
 *   - Zero modification to inventory.current_stock, menu_products, users, or audit logs
 *   - Produces identical canonical dataset for MariaDB/MySQL and Supabase PostgreSQL
 *   - Supports --as-of=YYYY-MM-DD (default: today Asia/Manila clamped <= 2026-12-12),
 *     --defense-cutoff (forces 2026-12-12), --dry-run, --skip-db, --skip-sql-dump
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
$hardStartDate = '2026-01-01';
$hardMaxDate   = '2026-12-12';

$opts = getopt('', ['as-of::', 'defense-cutoff', 'dry-run', 'skip-db', 'skip-sql-dump', 'seed::']);
$isDryRun     = isset($opts['dry-run']);
$skipDb       = isset($opts['skip-db']);
$skipSqlDump  = isset($opts['skip-sql-dump']);
$seedValue    = isset($opts['seed']) ? max(1, (int) $opts['seed']) : 20261212;

if (isset($opts['defense-cutoff'])) {
    $asOfDate = $hardMaxDate;
} elseif (!empty($opts['as-of']) && is_string($opts['as-of'])) {
    $rawAsOf = trim($opts['as-of']);
    $dtTest = DateTimeImmutable::createFromFormat('!Y-m-d', $rawAsOf, $tz);
    if (!$dtTest || $dtTest->format('Y-m-d') !== $rawAsOf) {
        fwrite(STDERR, "Invalid --as-of date '{$rawAsOf}'. Expected YYYY-MM-DD.\n");
        exit(1);
    }
    $asOfDate = $rawAsOf > $hardMaxDate ? $hardMaxDate : $rawAsOf;
} else {
    $todayManila = $nowManila->format('Y-m-d');
    $asOfDate = $todayManila > $hardMaxDate ? $hardMaxDate : $todayManila;
}

if ($asOfDate < $hardStartDate) {
    fwrite(STDERR, "Effective --as-of date ({$asOfDate}) is earlier than {$hardStartDate}.\n");
    exit(1);
}

$asOfCutoffTs = ($asOfDate === $nowManila->format('Y-m-d'))
    ? $nowManila->format('Y-m-d H:i:s')
    : ($asOfDate . ' 23:59:59');

mt_srand($seedValue);

echo "======================================================================\n";
echo "  CafeFlow 2026 Realistic Mock Dataset Generator (Asia/Manila)        \n";
echo "  Window: {$hardStartDate} 00:00:00 .. <= {$asOfCutoffTs}              \n";
echo "  Seed: {$seedValue} | Dry-Run: " . ($isDryRun ? 'YES' : 'NO') . "\n";
echo "======================================================================\n\n";

$pdo = db();

// -----------------------------------------------------------------------------
// 1. Load live catalog, size prices, inventory, and recipes (Read-Only)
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
    SELECT item_id, name, unit_measure, current_stock
      FROM inventory
     WHERE is_active = 1
     ORDER BY item_id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$invByName = [];
foreach ($invRows as $ir) {
    $invByName[strtolower(trim((string) $ir['name']))] = $ir;
}

// Check users available for cashier/cancellation attribution
$userRows = $pdo->query("SELECT user_id, username, role, status FROM users WHERE status = 'active' ORDER BY user_id ASC")->fetchAll(PDO::FETCH_ASSOC);
$baristaIds = [];
$managerIds = [];
foreach ($userRows as $ur) {
    if (strtolower($ur['role']) === 'manager') {
        $managerIds[] = (int) $ur['user_id'];
    } else {
        $baristaIds[] = (int) $ur['user_id'];
    }
}
$primaryBaristaId = $baristaIds[0] ?? ($managerIds[0] ?? 1);
$primaryManagerId = $managerIds[0] ?? $primaryBaristaId;

// -----------------------------------------------------------------------------
// 2. Ownership Dry-Run Inspection & Collision Safeguard
// -----------------------------------------------------------------------------
$tsCol = db_qi($pdo, 'timestamp');
$existingMockStats = $pdo->query("
    SELECT COUNT(*) AS cnt,
           COALESCE(MIN(transaction_id), 0) AS min_id,
           COALESCE(MAX(transaction_id), 0) AS max_id,
           COALESCE(SUM(CASE WHEN status = 'Completed' THEN total_amount ELSE 0 END), 0) AS completed_rev
      FROM transactions
     WHERE COALESCE(is_mock, 0) = 1
")->fetch(PDO::FETCH_ASSOC);

$preservedStats = $pdo->query("
    SELECT COUNT(*) AS cnt,
           COALESCE(MIN(transaction_id), 0) AS min_id,
           COALESCE(MAX(transaction_id), 0) AS max_id,
           COALESCE(SUM(CASE WHEN status = 'Completed' THEN total_amount ELSE 0 END), 0) AS completed_rev
      FROM transactions
     WHERE COALESCE(is_mock, 0) = 0
")->fetch(PDO::FETCH_ASSOC);

// Guard: verify no unflagged 2025 or post-Dec-12 mock rows masquerade as genuine
$suspiciousGenuine = $pdo->query("
    SELECT COUNT(*)
      FROM transactions
     WHERE COALESCE(is_mock, 0) = 0
       AND ({$tsCol} < '2026-01-01 00:00:00' OR {$tsCol} >= '2026-12-13 00:00:00')
")->fetchColumn();

if ((int) $suspiciousGenuine > 0) {
    fwrite(STDERR, "ABORT: Detected {$suspiciousGenuine} record(s) with is_mock = 0 outside [2026-01-01 .. 2026-12-12]. Verify ownership / repair legacy flags before running reseeder.\n");
    exit(1);
}

$maxPreservedTxId = (int) ($preservedStats['max_id'] ?? 0);
$maxPreservedTiId = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) FROM transaction_items WHERE transaction_id IN (SELECT transaction_id FROM transactions WHERE COALESCE(is_mock, 0) = 0)")->fetchColumn();
$maxPreservedOiId = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) FROM order_ingredients WHERE transaction_id IN (SELECT transaction_id FROM transactions WHERE COALESCE(is_mock, 0) = 0)")->fetchColumn();
$maxPreservedWlId = (int) $pdo->query("SELECT COALESCE(MAX(waste_id), 0) FROM waste_log WHERE (transaction_id IS NULL AND reason NOT LIKE '%[Mock]%') OR transaction_id IN (SELECT transaction_id FROM transactions WHERE COALESCE(is_mock, 0) = 0)")->fetchColumn();

// Start IDs strictly above ALL preserved records across both environments
$txIdCounter       = max(40001, $maxPreservedTxId + 1001);
$txItemIdCounter   = max(200001, $maxPreservedTiId + 1001);
$orderIngIdCounter = max(300001, $maxPreservedOiId + 1001);
$wasteIdCounter    = max(50001, $maxPreservedWlId + 1001);

// -----------------------------------------------------------------------------
// 3. Category & Product Popularity Configuration (Phase 3)
// -----------------------------------------------------------------------------
// Target shares: Coffee 40%, Milk Series 20%, Milk Tea 15%, Fruit Tea & Lemonade 15%, Croffles & Food 10%
function mapMacroCategory(string $cat): string
{
    $c = strtolower(trim($cat));
    if ($c === 'coffee') return 'coffee';
    if ($c === 'milk series') return 'milk_series';
    if ($c === 'milk tea') return 'milk_tea';
    if (str_contains($c, 'fruit tea') || str_contains($c, 'lemonade')) return 'fruit_tea';
    return 'food';
}

$productsByMacro = ['coffee' => [], 'milk_series' => [], 'milk_tea' => [], 'fruit_tea' => [], 'food' => []];
foreach ($products as $p) {
    $productsByMacro[mapMacroCategory((string) $p['category'])][] = $p;
}

// Product weights within each category (matches prompt highlights & authentic cafe preferences)
$productWeights = [
    // Coffee (40%)
    42 => 36, // Spanish Latte
    2  => 24, // Caffé Latte
    41 => 20, // Americano
    43 => 20, // Caramel Macchiato
    7  => 14, // Biscoff Latte
    4  => 11, // White Mocha
    6  => 11, // Salted Caramel
    // Milk Series (20%)
    31 => 28, // Matcha Latte
    28 => 18, // Strawberry Milk
    29 => 15, // Mango Milk
    36 => 15, // Strawberry Matcha
    37 => 12, // White Choco Matcha
    32 => 12, // Black Forest
    30 => 10, // Blueberry Milk
    33 => 10, // Nata Strawberry
    34 => 10, // Nata Mango
    35 => 10, // Pearl Mango
    // Milk Tea (15%)
    24 => 30, // Brown Sugar Pearl Milk Tea
    22 => 18, // Cream Cheese & Cake Milk Tea
    23 => 16, // Oreo Cream Cheese Milk Tea
    25 => 14, // Cake Milk Tea
    26 => 14, // Oreo Milk Tea
    27 => 12, // Nata Milk Tea
    // Fruit Tea / Lemonade (15%)
    21 => 30, // DK Signature (Passion Fruit)
    19 => 24, // Kumquat Lemonade
    20 => 20, // Lemonade w/ Chia Seeds
    18 => 14, // Italian Soda
    // Croffles & Food (10%)
    12 => 20, // Croffle Biscoff
    45 => 18, // French Fries
    44 => 16, // Butter Croissant
    10 => 14, // Croffle Nutella
    13 => 13, // Croffle Biscoff Cream
    9  => 10, // Croffle Dark Choco
    8  => 9,  // Croffle White Choco
    11 => 9,  // Croffle Caramel Fudge
    14 => 9,  // Croffle Nutella Alcapone
    15 => 9,  // Croffle Cookies & Cream
    16 => 8,  // Croffle Banana Nutella
    17 => 8,  // Croffle Strawberry Choco
    38 => 10, // Sandwich Overload (Spam & Egg)
    39 => 9,  // Sandwich Overload (Ham & Egg)
    40 => 8,  // Sandwich Overload (Chicken)
];

function pickWeightedKey(array $weights): string|int
{
    $total = array_sum($weights);
    if ($total <= 0) {
        return array_key_first($weights);
    }
    $r = mt_rand(1, (int) $total);
    $acc = 0;
    foreach ($weights as $k => $w) {
        $acc += (int) $w;
        if ($r <= $acc) {
            return $k;
        }
    }
    return array_key_first($weights);
}

function pickProductForOrder(int $month, array $productsByMacro, array $weights): array
{
    // Base category shares: Coffee 40, Milk Series 20, Milk Tea 15, Fruit Tea 15, Food 10
    $catWeights = [
        'coffee'      => 40,
        'milk_series' => 20,
        'milk_tea'    => 15,
        'fruit_tea'   => 15,
        'food'        => 10,
    ];
    // Subtle seasonal shift: summer increases iced refreshers; rainy/Dec leans slightly more coffee & food
    if ($month >= 3 && $month <= 5) {
        $catWeights = ['coffee' => 36, 'milk_series' => 22, 'milk_tea' => 15, 'fruit_tea' => 18, 'food' => 9];
    } elseif ($month === 7 || $month === 8 || $month === 12) {
        $catWeights = ['coffee' => 44, 'milk_series' => 18, 'milk_tea' => 14, 'fruit_tea' => 12, 'food' => 12];
    }

    $chosenMacro = (string) pickWeightedKey($catWeights);
    $pool = $productsByMacro[$chosenMacro] ?? $productsByMacro['coffee'];
    $wMap = [];
    foreach ($pool as $idx => $prod) {
        $pid = (int) $prod['product_id'];
        $wMap[$idx] = $weights[$pid] ?? 10;
    }
    $pickedIdx = (int) pickWeightedKey($wMap);
    return $pool[$pickedIdx];
}

function resolveValidVariant(array $product, array $sizesByProduct, int $month): array
{
    $pid = (int) $product['product_id'];
    $cat = strtolower((string) ($product['category'] ?? ''));
    $sizes = $sizesByProduct[$pid] ?? [];

    if (empty($sizes)) {
        return [
            'price'      => round((float) $product['price'], 2),
            'size_code'  => null,
            'size_label' => null,
            'size_oz'    => null,
        ];
    }

    if (count($sizes) === 1) {
        $only = $sizes[0];
        return [
            'price'      => round((float) $only['price'], 2),
            'size_code'  => $only['size_code'],
            'size_label' => $only['size_label'],
            'size_oz'    => $only['size_oz'] !== null ? (int) $only['size_oz'] : null,
        ];
    }

    if ($cat === 'coffee') {
        // Hot coffee ~38% in cooler rainy/Ber-months, ~24% in summer, ~31% baseline
        $hotShare = ($month >= 3 && $month <= 5) ? 24 : (($month === 7 || $month === 8 || $month === 12) ? 38 : 31);
        $wantHot = (mt_rand(1, 100) <= $hotShare);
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

    // Dual-size Tall (16oz) vs Grande (22oz): 66% Tall, 34% Grande
    $wantGrande = (mt_rand(1, 100) <= 34);
    foreach ($sizes as $s) {
        $oz = (int) ($s['size_oz'] ?? 0);
        if ($wantGrande && $oz === 22) {
            return ['price' => round((float) $s['price'], 2), 'size_code' => $s['size_code'], 'size_label' => $s['size_label'], 'size_oz' => $oz];
        }
        if (!$wantGrande && $oz === 16) {
            return ['price' => round((float) $s['price'], 2), 'size_code' => $s['size_code'], 'size_label' => $s['size_label'], 'size_oz' => $oz];
        }
    }

    $first = $sizes[0];
    return [
        'price'      => round((float) $first['price'], 2),
        'size_code'  => $first['size_code'],
        'size_label' => $first['size_label'],
        'size_oz'    => $first['size_oz'] !== null ? (int) $first['size_oz'] : null,
    ];
}

// Operating hours: 1:00 PM - 9:00 PM (13:00 - 20:59)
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

function pickOrderTimestamp(string $dateStr, array $slots, string $maxTs): ?string
{
    $wMap = [];
    foreach ($slots as $idx => $s) {
        $wMap[$idx] = $s['weight'];
    }
    $picked = $slots[(int) pickWeightedKey($wMap)];
    $h = $picked['h'];
    $m = mt_rand(2, 57);
    $s = mt_rand(3, 56);
    $ts = sprintf('%s %02d:%02d:%02d', $dateStr, $h, $m, $s);
    if ($ts > $maxTs) {
        // Clamp earlier in same afternoon if running live on cutoff day
        $maxDt = strtotime($maxTs);
        $openDt = strtotime("{$dateStr} 13:00:00");
        if ($maxDt <= $openDt) {
            return null;
        }
        $ts = date('Y-m-d H:i:s', mt_rand($openDt, $maxDt));
    }
    return $ts;
}

// -----------------------------------------------------------------------------
// 4. Phase 2 Monthly Targets & Daily Operating Schedule (2026-01-01 .. cutoff)
// -----------------------------------------------------------------------------
$monthlyTargetsPhp = [
    1  => 22000.0,
    2  => 22000.0,
    3  => 27000.0,
    4  => 34000.0,
    5  => 30000.0,
    6  => 23000.0,
    7  => 17000.0,
    8  => 16000.0,
    9  => 18000.0,
    10 => 21000.0,
    11 => 24000.0,
    12 => 12000.0, // Dec 1-12 only
];

// Philippine 2026 Holidays & Tourism Dates (not all open!)
$forcedClosedDates = [
    '2026-01-01' => 'New Year Day closure',
    '2026-01-12' => 'Deep equipment cleaning',
    '2026-02-09' => 'Staff rest day',
    '2026-07-13' => 'Habagat monsoon squall closure',
    '2026-07-14' => 'Habagat monsoon squall closure',
    '2026-07-27' => 'Monsoon flood road closure',
    '2026-08-10' => 'Habagat storm closure',
    '2026-08-11' => 'Habagat storm closure',
    '2026-08-24' => 'Coastal storm downtime',
    '2026-09-14' => 'Preventative espresso maintenance',
    '2026-11-02' => 'All Souls Day family holiday closure',
    '2026-12-07' => 'Pre-fiesta prep / rest day',
];

$holidayMultipliers = [
    '2026-01-02' => 1.25,
    '2026-02-17' => 1.22, // Chinese New Year 2026
    '2026-02-25' => 1.15, // EDSA
    '2026-04-02' => 1.45, // Maundy Thursday (Holy Week)
    '2026-04-03' => 1.38, // Good Friday (Holy Week)
    '2026-04-04' => 1.95, // Black Saturday Beach Peak
    '2026-04-05' => 1.85, // Easter Sunday Beach Peak
    '2026-04-09' => 1.28, // Araw ng Kagitingan
    '2026-05-01' => 1.40, // Labor Day Long Weekend
    '2026-06-12' => 1.32, // Independence Day Long Weekend
    '2026-08-21' => 1.18, // Ninoy Aquino Day
    '2026-08-31' => 1.22, // National Heroes Day
    '2026-11-01' => 1.30, // All Saints Day
    '2026-11-30' => 1.35, // Bonifacio Day Long Weekend
    '2026-12-08' => 1.40, // Immaculate Conception
    '2026-12-12' => 1.35, // Pre-Christmas weekend / Defense Eve
];

// Average expected spend per completed order (~₱171 across ~72/21/5/2 basket mix & size weights)
$expectedAovBaseline = 171.0;

// Pre-build open/closed calendar per month and normalized demand weights
$calendarPlan = []; // dateStr => ['month', 'open', 'weight', 'is_weekend', 'is_holiday', 'weather']
for ($m = 1; $m <= 12; $m++) {
    $daysInM = (int) cal_days_in_month(CAL_GREGORIAN, $m, 2026);
    $monthDays = [];
    $openWeights = [];

    for ($d = 1; $d <= $daysInM; $d++) {
        $dStr = sprintf('2026-%02d-%02d', $m, $d);
        if ($dStr > $asOfDate) {
            break;
        }
        $dt = new DateTimeImmutable($dStr, $tz);
        $dow = (int) $dt->format('N'); // 1=Mon..7=Sun

        // Closure determination: target ~44 closed days over Jan 1-Dec 12 (~3-6/mo, fewer in Apr/Dec, more in Jul/Aug)
        $isClosed = isset($forcedClosedDates[$dStr]);
        if (!$isClosed && !isset($holidayMultipliers[$dStr])) {
            if ($dow === 1) {
                $baseClose = ($m >= 7 && $m <= 9) ? 0.62 : (($m === 4 || $m === 5 || $m === 12) ? 0.30 : 0.48);
            } elseif ($dow === 2) {
                $baseClose = ($m >= 7 && $m <= 9) ? 0.48 : (($m === 4 || $m === 5 || $m === 12) ? 0.20 : 0.34);
            } elseif ($dow === 3 && ($m === 7 || $m === 8 || $m === 1 || $m === 9)) {
                $baseClose = ($m === 7 || $m === 8) ? 0.22 : 0.12;
            } else {
                $baseClose = 0.0;
            }
            $isClosed = ((mt_rand(1, 1000) / 1000.0) < $baseClose);
        }

        // Day-of-week demand weight
        $dowW = match ($dow) {
            6       => 1.78, // Saturday beach peak
            7       => 1.48, // Sunday beach departure
            5       => 1.32, // Friday arrival
            4       => 0.94,
            3       => 0.88,
            2       => 0.78,
            default => 0.74, // Monday
        };

        // Quincena payday effect (15, 30, 31 + next day)
        $dom = (int) $dt->format('j');
        $paydayW = (in_array($dom, [15, 16, 29, 30, 31], true)) ? 1.18 : 1.0;

        // Holiday multiplier
        $holW = $holidayMultipliers[$dStr] ?? 1.0;

        // Simulated coastal weather factor (explicitly synthetic)
        $wRoll = mt_rand(1, 100);
        if ($m === 7 || $m === 8) {
            $weatherFactor = ($wRoll <= 32) ? 0.72 : (($wRoll >= 88) ? 1.15 : 0.95);
        } elseif ($m >= 3 && $m <= 5) {
            $weatherFactor = ($wRoll <= 10) ? 0.85 : (($wRoll >= 68) ? 1.18 : 1.02);
        } else {
            $weatherFactor = ($wRoll <= 18) ? 0.82 : (($wRoll >= 82) ? 1.14 : 1.00);
        }

        // Organic daily noise (avoid repeating rigid schedules)
        $noise = mt_rand(82, 120) / 100.0;

        $w = $dowW * $paydayW * $holW * $weatherFactor * $noise;
        $monthDays[$dStr] = [
            'month'      => $m,
            'open'       => !$isClosed,
            'weight'     => $isClosed ? 0.0 : $w,
            'is_weekend' => ($dow >= 5),
            'is_holiday' => isset($holidayMultipliers[$dStr]),
        ];
        if (!$isClosed) {
            $openWeights[$dStr] = $w;
        }
    }

    // Scale open day expected order count to calibrate cleanly toward monthly PHP target
    $sumW = array_sum($openWeights);
    $targetRev = $monthlyTargetsPhp[$m] ?? 20000.0;
    if ($m === 12 && $asOfDate < '2026-12-12') {
        $elapsedDec = max(1, (int) substr($asOfDate, 8, 2));
        $targetRev *= ($elapsedDec / 12.0);
    }
    $targetOrders = $targetRev / $expectedAovBaseline;

    foreach ($monthDays as $dStr => $info) {
        if (!$info['open'] || $sumW <= 0) {
            $info['target_orders'] = 0;
        } else {
            $rawOrd = ($info['weight'] / $sumW) * $targetOrders;
            $ord = (int) round($rawOrd);
            if ($ord < 1 && (mt_rand(1, 100) <= 75)) {
                $ord = 1;
            }
            $info['target_orders'] = $ord;
        }
        $calendarPlan[$dStr] = $info;
    }
}

// -----------------------------------------------------------------------------
// 5. Generate Transactions, Line Items, Immutable Recipes & Waste Logs
// -----------------------------------------------------------------------------
$allTransactions = [];
$allTransactionItems = [];
$allOrderIngredients = [];
$allWasteLogs = [];

$monthlyStats = [];
$categoryCounts = ['coffee' => 0, 'milk_series' => 0, 'milk_tea' => 0, 'fruit_tea' => 0, 'food' => 0];
$basketSizeCounts = [1 => 0, 2 => 0, 3 => 0, 4 => 0];
$totalOpenDays = 0;
$totalClosedDays = 0;
$cashCount = 0;
$gcashCount = 0;
$prePrepCancelled = 0;
$postPrepCancelled = 0;

$manualWasteScenarios = [
    ['item' => 'Arla full cream milk',     'unit' => 'ml',  'amount' => 250.0, 'reason' => '[Mock] Spoilage: opened milk carton past refrigerator hold window'],
    ['item' => 'Emborg full cream milk',   'unit' => 'ml',  'amount' => 300.0, 'reason' => '[Mock] Preparation spill: steaming pitcher tipped at espresso bar'],
    ['item' => 'Beans (Robusta, Arabica)', 'unit' => 'g',   'amount' => 36.0,  'reason' => '[Mock] Grinder calibration purge during dial-in check'],
    ['item' => 'Matcha powder',            'unit' => 'g',   'amount' => 20.0,  'reason' => '[Mock] Preparation error: clumped whisk batch discarded'],
    ['item' => 'Black tea base',           'unit' => 'ml',  'amount' => 450.0, 'reason' => '[Mock] Spoilage: brewed tea base past shelf holding time'],
    ['item' => '16oz cup',                 'unit' => 'pcs', 'amount' => 2.0,   'reason' => '[Mock] Damaged packaging: cracked cup rims discovered in sleeve'],
    ['item' => '22oz cup',                 'unit' => 'pcs', 'amount' => 2.0,   'reason' => '[Mock] Damaged packaging: dropped cups during rush restock'],
    ['item' => '12oz Hot cup & lid',       'unit' => 'pcs', 'amount' => 2.0,   'reason' => '[Mock] Damaged packaging: warped lid seal discarded'],
    ['item' => 'Croissant',                'unit' => 'pcs', 'amount' => 1.0,   'reason' => '[Mock] Preparation error: over-toasted pastry batch discarded'],
    ['item' => 'Tapioca pearls (Boba)',    'unit' => 'g',   'amount' => 140.0, 'reason' => '[Mock] Spoilage: remaining cooked pearls hardened after evening shift'],
    ['item' => 'Caramel sauce',            'unit' => 'ml',  'amount' => 60.0,  'reason' => '[Mock] Calibration / nozzle clog purge on drizzle bottle'],
    ['item' => 'Egg',                      'unit' => 'pcs', 'amount' => 1.0,   'reason' => '[Mock] Preparation spill: cracked egg dropped at sandwich station'],
];

$prePrepCancelReasons = [
    'Customer changed mind before drink preparation started',
    'Duplicate POS ticket voided before barista brewing',
    'Customer could not complete GCash transfer before prep',
];
$postPrepCancelReasons = [
    'Wrong milk/drink size brewed during peak wave',
    'Spilled prepared beverage before counter handoff',
    'Customer left urgently after beverage was already brewed',
];

foreach ($calendarPlan as $dateStr => $dayInfo) {
    $m = (int) $dayInfo['month'];
    if (!isset($monthlyStats[$m])) {
        $monthlyStats[$m] = ['gross' => 0.0, 'completed' => 0, 'cancelled' => 0, 'open_days' => 0, 'closed_days' => 0];
    }
    if (!$dayInfo['open']) {
        $monthlyStats[$m]['closed_days']++;
        $totalClosedDays++;
        continue;
    }

    $monthlyStats[$m]['open_days']++;
    $totalOpenDays++;
    $nOrdersToday = (int) $dayInfo['target_orders'];

    for ($o = 0; $o < $nOrdersToday; $o++) {
        $ts = pickOrderTimestamp($dateStr, $afternoonSlots, $asOfCutoffTs);
        if ($ts === null) {
            continue;
        }

        // Basket size: ~70% 1 item, ~22% 2 items, ~6% 3 items, ~2% 4 items (bigger bias on weekends/holidays)
        $bRoll = mt_rand(1, 100);
        if ($dayInfo['is_weekend'] || $dayInfo['is_holiday']) {
            $numItems = ($bRoll > 97) ? 4 : (($bRoll > 91) ? 3 : (($bRoll > 69) ? 2 : 1));
        } else {
            $numItems = ($bRoll > 99) ? 4 : (($bRoll > 96) ? 3 : (($bRoll > 77) ? 2 : 1));
        }
        $basketSizeCounts[$numItems]++;

        $orderItems = [];
        $subtotal = 0.0;
        for ($it = 0; $it < $numItems; $it++) {
            $prod = pickProductForOrder($m, $productsByMacro, $productWeights);
            $variant = resolveValidVariant($prod, $sizesByProduct, $m);
            $qty = (mt_rand(1, 100) <= 99) ? 1 : 2;
            $uPrice = $variant['price'];

            $categoryCounts[mapMacroCategory((string) $prod['category'])]++;

            $orderItems[] = [
                'id'           => $txItemIdCounter++,
                'product_id'   => (int) $prod['product_id'],
                'product_name' => (string) $prod['name'],
                'base_name'    => (string) $prod['name'],
                'category'     => (string) $prod['category'],
                'quantity'     => $qty,
                'unit_price'   => $uPrice,
                'size_code'    => $variant['size_code'],
                'size_label'   => $variant['size_label'],
                'size_oz'      => $variant['size_oz'],
            ];
            $subtotal += ($uPrice * $qty);
        }
        $subtotal = round($subtotal, 2);

        $txId = $txIdCounter++;

        // Discounts (~4% realistic senior/PWD/promo using zero personal PII)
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

        // Payment: ~80% Cash, ~20% GCash
        $isGcash = (mt_rand(1, 100) <= 20);
        $paymentMethod = $isGcash ? 'GCash' : 'Cash';
        if ($isGcash) {
            $gcashCount++;
            $amountPaid = $total;
            $changeDue = 0.0;
            $refNumber = '900' . str_pad((string) $txId, 5, '0', STR_PAD_LEFT) . str_pad((string) mt_rand(1000, 9999), 4, '0', STR_PAD_LEFT);
        } else {
            $cashCount++;
            if ($total <= 100.0) {
                $amountPaid = 100.0;
            } elseif ($total <= 200.0) {
                $amountPaid = (mt_rand(1, 100) <= 75) ? 200.0 : 500.0;
            } elseif ($total <= 500.0) {
                $amountPaid = 500.0;
            } else {
                $amountPaid = ceil($total / 500.0) * 500.0;
            }
            $changeDue = round($amountPaid - $total, 2);
            $refNumber = null;
        }

        $cashierId = (mt_rand(1, 100) <= 85) ? $primaryBaristaId : $primaryManagerId;

        // Cancellation rate ~3.0% (no Pending synthetic orders)
        $isCancelled = (mt_rand(1, 1000) <= 30);
        $status = $isCancelled ? 'Cancelled' : 'Completed';
        $cancelledBy = null;
        $cancelledAt = null;
        $cancelReason = null;
        $wasPrepared = true;

        if ($isCancelled) {
            $monthlyStats[$m]['cancelled']++;
            $cancelledBy = $primaryManagerId;
            $cUnix = min(strtotime($ts) + mt_rand(90, 420), strtotime($asOfCutoffTs));
            $cancelledAt = date('Y-m-d H:i:s', max(strtotime($ts), $cUnix));
            // 40% cancelled BEFORE prep (0 ingredient consumption & 0 waste), 60% AFTER prep
            $wasPrepared = (mt_rand(1, 100) > 40);
            if ($wasPrepared) {
                $postPrepCancelled++;
                $cancelReason = '[Mock] ' . $postPrepCancelReasons[array_rand($postPrepCancelReasons)];
            } else {
                $prePrepCancelled++;
                $cancelReason = '[Mock] ' . $prePrepCancelReasons[array_rand($prePrepCancelReasons)];
            }
        } else {
            $monthlyStats[$m]['completed']++;
            $monthlyStats[$m]['gross'] += $total;
        }

        $allTransactions[] = [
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
            'idempotency_key'      => 'mock_dk_2026_' . $txId,
            'stock_deducted'       => (!$isCancelled || $wasPrepared) ? 1 : 0,
            'is_mock'              => 1,
            'timestamp'            => $ts,
        ];

        $aggregatedOrdIngs = [];
        foreach ($orderItems as $oi) {
            $oi['transaction_id'] = $txId;
            $allTransactionItems[] = $oi;

            // Only Completed or post-prep Cancelled orders consumed ingredients
            if (!$isCancelled || $wasPrepared) {
                $prodForEngine = [
                    'product_id' => $oi['product_id'],
                    'name'       => $oi['base_name'],
                    'category'   => $oi['category'],
                ];
                $cons = calculate_product_consumption($prodForEngine, $oi['size_code'], (int) $oi['quantity'], $pdo, $oi['size_label']);
                foreach ($cons as $c) {
                    $iid = (int) $c['item_id'];
                    if (!isset($aggregatedOrdIngs[$iid])) {
                        $aggregatedOrdIngs[$iid] = [
                            'item_id'     => $iid,
                            'item_name'   => (string) $c['name'],
                            'unit'        => (string) $c['unit'],
                            'amount_used' => 0.0,
                        ];
                    }
                    $aggregatedOrdIngs[$iid]['amount_used'] += (float) $c['amount'];
                }
            }
        }

        // Record immutable order_ingredients snapshot (matching production checkout)
        foreach ($aggregatedOrdIngs as $ingSnap) {
            $amtRounded = round($ingSnap['amount_used'], 2);
            if ($amtRounded <= 0) {
                continue;
            }
            $allOrderIngredients[] = [
                'id'             => $orderIngIdCounter++,
                'transaction_id' => $txId,
                'item_id'        => $ingSnap['item_id'],
                'item_name'      => $ingSnap['item_name'],
                'unit'           => $ingSnap['unit'],
                'amount_used'    => $amtRounded,
                'created_at'     => $ts,
            ];
        }

        // Log waste ONLY for post-prep cancellations (pre-prep orders produce 0 ingredient waste)
        if ($isCancelled && $wasPrepared) {
            $firstOi = $orderItems[0];
            foreach ($aggregatedOrdIngs as $ingSnap) {
                $amtRounded = round($ingSnap['amount_used'], 2);
                if ($amtRounded <= 0) {
                    continue;
                }
                $cCents = estimate_ingredient_cost_cents($ingSnap['item_name'], $ingSnap['unit'], $amtRounded);
                $allWasteLogs[] = [
                    'waste_id'           => $wasteIdCounter++,
                    'transaction_id'     => $txId,
                    'product_id'         => $firstOi['product_id'],
                    'product_name'       => $firstOi['product_name'],
                    'size_code'          => $firstOi['size_code'],
                    'size_label'         => $firstOi['size_label'],
                    'quantity'           => (int) $firstOi['quantity'],
                    'item_id'            => $ingSnap['item_id'],
                    'item_name'          => $ingSnap['item_name'],
                    'unit'               => $ingSnap['unit'],
                    'amount_wasted'      => $amtRounded,
                    'cost_cents'         => $cCents,
                    'estimated_cost_php' => round($cCents / 100.0, 2),
                    'wasted_by_user_id'  => $cashierId,
                    'reason'             => $cancelReason,
                    'wasted_at'          => $cancelledAt,
                ];
            }
        }
    } // end daily orders

    // Periodic synthetic operational manual waste (~1.4x/week on open days)
    if (mt_rand(1, 100) <= 20) {
        $mTime = pickOrderTimestamp($dateStr, $afternoonSlots, $asOfCutoffTs);
        if ($mTime !== null) {
            $sc = $manualWasteScenarios[array_rand($manualWasteScenarios)];
            $invItem = $invByName[strtolower($sc['item'])] ?? ($invRows[0] ?? null);
            if ($invItem) {
                $cCents = estimate_ingredient_cost_cents((string) $invItem['name'], $sc['unit'], (float) $sc['amount']);
                $allWasteLogs[] = [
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

// -----------------------------------------------------------------------------
// 6. Compute Pre-Migration Summary & Preview
// -----------------------------------------------------------------------------
$totalCompleted = count(array_filter($allTransactions, fn($t) => $t['status'] === 'Completed'));
$totalCancelled = count(array_filter($allTransactions, fn($t) => $t['status'] === 'Cancelled'));
$totalCompletedRev = array_sum(array_map(fn($t) => $t['status'] === 'Completed' ? $t['total_amount'] : 0.0, $allTransactions));
$avgTicket = $totalCompleted > 0 ? ($totalCompletedRev / $totalCompleted) : 0.0;
$cancelPct = ($totalCompleted + $totalCancelled) > 0 ? ($totalCancelled / ($totalCompleted + $totalCancelled)) * 100.0 : 0.0;

echo "--- Dry-Run / Pre-Migration Ownership Preview ---\n";
echo sprintf("  Preserved Genuine Transactions (is_mock=0): %d rows (IDs %d..%d, Completed PHP %.2f)\n",
    (int) $preservedStats['cnt'], (int) $preservedStats['min_id'], (int) $preservedStats['max_id'], (float) $preservedStats['completed_rev']);
echo sprintf("  Legacy Synthetic Transactions to Replace:   %d rows (IDs %d..%d, Completed PHP %.2f)\n",
    (int) $existingMockStats['cnt'], (int) $existingMockStats['min_id'], (int) $existingMockStats['max_id'], (float) $existingMockStats['completed_rev']);
echo "  Ambiguous Unclassified Outside Cutoff:      0 rows (verified safe)\n\n";

echo "--- 2026 Synthetic Generation Calibration Preview ---\n";
foreach ($monthlyStats as $m => $ms) {
    echo sprintf("  2026-%02d | Open: %2dd | Closed: %2dd | Comp: %3d | Canc: %2d | Gross: PHP %9.2f\n",
        $m, $ms['open_days'], $ms['closed_days'], $ms['completed'], $ms['cancelled'], $ms['gross']);
}
echo str_repeat('-', 72) . "\n";
echo sprintf("  Open Days: %d | Closed Days: %d\n", $totalOpenDays, $totalClosedDays);
echo sprintf("  Completed Orders: %d | Cancelled Orders: %d (%.2f%% -> Pre-Prep: %d, Post-Prep: %d)\n",
    $totalCompleted, $totalCancelled, $cancelPct, $prePrepCancelled, $postPrepCancelled);
echo sprintf("  Total Completed Gross: PHP %.2f | Avg Ticket: PHP %.2f\n", $totalCompletedRev, $avgTicket);
echo sprintf("  Payment Split: Cash=%d (%.1f%%), GCash=%d (%.1f%%)\n",
    $cashCount, ($cashCount / max(1, count($allTransactions))) * 100.0,
    $gcashCount, ($gcashCount / max(1, count($allTransactions))) * 100.0);
echo sprintf("  New IDs: tx=%d..%d | ti=%d..%d | oi=%d..%d | wl=%d..%d\n\n",
    40001, $txIdCounter - 1, 200001, $txItemIdCounter - 1, 300001, $orderIngIdCounter - 1, 50001, $wasteIdCounter - 1);

if ($isDryRun) {
    echo "[DRY-RUN COMPLETE] Zero database records or SQL dump files were modified.\n";
    exit(0);
}

// -----------------------------------------------------------------------------
// 7. Build Combined waste_report_summary (Preserved + Synthetic)
// -----------------------------------------------------------------------------
function computeWasteSummaryRows(array $wasteLogs, array $cancelledTxs, int $startId = 50001): array
{
    $daily = [];
    $hourly = [];
    foreach ($wasteLogs as $w) {
        $dt = substr((string) $w['wasted_at'], 0, 10);
        $hr = (int) substr((string) $w['wasted_at'], 11, 2);
        $amt = (float) $w['amount_wasted'];
        $cc  = (int) $w['cost_cents'];
        $daily[$dt]['events'] = ($daily[$dt]['events'] ?? 0) + 1;
        $daily[$dt]['amount'] = ($daily[$dt]['amount'] ?? 0.0) + $amt;
        $daily[$dt]['cost_cents'] = ($daily[$dt]['cost_cents'] ?? 0) + $cc;
        $daily[$dt]['income_cents'] = $daily[$dt]['income_cents'] ?? 0;

        $hk = "{$dt}_{$hr}";
        $hourly[$hk]['date'] = $dt;
        $hourly[$hk]['hour'] = $hr;
        $hourly[$hk]['events'] = ($hourly[$hk]['events'] ?? 0) + 1;
        $hourly[$hk]['amount'] = ($hourly[$hk]['amount'] ?? 0.0) + $amt;
        $hourly[$hk]['cost_cents'] = ($hourly[$hk]['cost_cents'] ?? 0) + $cc;
        $hourly[$hk]['income_cents'] = $hourly[$hk]['income_cents'] ?? 0;
    }
    foreach ($cancelledTxs as $ct) {
        $tsUse = (string) ($ct['cancelled_at'] ?: $ct['timestamp']);
        $dt = substr($tsUse, 0, 10);
        $hr = (int) substr($tsUse, 11, 2);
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

    $out = [];
    $id = $startId;
    ksort($daily);
    foreach ($daily as $dt => $agg) {
        $out[] = [
            'summary_id'              => $id++,
            'summary_date'            => $dt,
            'summary_hour'            => 255,
            'period_type'             => 'daily',
            'total_events'            => $agg['events'],
            'total_items_wasted'      => round($agg['amount'], 2),
            'total_cost_cents'        => $agg['cost_cents'],
            'total_income_loss_cents' => $agg['income_cents'],
        ];
    }
    ksort($hourly);
    foreach ($hourly as $agg) {
        $out[] = [
            'summary_id'              => $id++,
            'summary_date'            => $agg['date'],
            'summary_hour'            => $agg['hour'],
            'period_type'             => 'hourly',
            'total_events'            => $agg['events'],
            'total_items_wasted'      => round($agg['amount'], 2),
            'total_cost_cents'        => $agg['cost_cents'],
            'total_income_loss_cents' => $agg['income_cents'],
        ];
    }
    return $out;
}

$preservedWaste = $pdo->query("
    SELECT wasted_at, amount_wasted, cost_cents
      FROM waste_log
     WHERE (transaction_id IS NULL AND reason NOT LIKE '%[Mock]%')
        OR transaction_id IN (SELECT transaction_id FROM transactions WHERE COALESCE(is_mock, 0) = 0)
")->fetchAll(PDO::FETCH_ASSOC);

$preservedCancelledTx = $pdo->query("
    SELECT cancelled_at, {$tsCol} AS timestamp, total_amount
      FROM transactions
     WHERE COALESCE(is_mock, 0) = 0 AND status IN ('Cancelled', 'Voided')
")->fetchAll(PDO::FETCH_ASSOC);

$allSummaryRows = computeWasteSummaryRows(
    array_merge($preservedWaste, $allWasteLogs),
    array_merge($preservedCancelledTx, array_filter($allTransactions, fn($t) => $t['status'] === 'Cancelled')),
    max(50001, $maxPreservedWlId + 1001)
);

// -----------------------------------------------------------------------------
// 8. Transactional Local MariaDB Re-Seed (If enabled)
// -----------------------------------------------------------------------------
if (!$skipDb) {
    echo "Applying transactional re-seed to active database...\n";
    $pdo->beginTransaction();
    try {
        // Delete ONLY verified synthetic rows (never touch genuine is_mock = 0 rows)
        $pdo->exec("DELETE FROM transaction_items WHERE transaction_id IN (SELECT transaction_id FROM transactions WHERE is_mock = 1)");
        $pdo->exec("DELETE FROM order_ingredients WHERE transaction_id IN (SELECT transaction_id FROM transactions WHERE is_mock = 1)");
        $pdo->exec("DELETE FROM waste_log WHERE (transaction_id IS NULL AND reason LIKE '%[Mock]%') OR transaction_id IN (SELECT transaction_id FROM transactions WHERE is_mock = 1)");
        $pdo->exec("DELETE FROM transactions WHERE is_mock = 1");
        $pdo->exec("DELETE FROM waste_report_summary");

        $txStmt = $pdo->prepare("
            INSERT INTO transactions (
                transaction_id, cashier_user_id, total_amount, amount_paid, change_due,
                subtotal, tax, discount, discount_type, discount_rate, discount_id_no,
                discount_reason, status, cancelled_by_user_id, cancelled_at, cancellation_reason,
                payment_method, reference_number, idempotency_key, stock_deducted, is_mock, timestamp
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($allTransactions as $t) {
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
        foreach ($allTransactionItems as $ti) {
            $tiStmt->execute([
                $ti['id'], $ti['transaction_id'], $ti['product_id'], $ti['product_name'],
                $ti['quantity'], $ti['unit_price'], $ti['size_code'], $ti['size_label'], $ti['size_oz'],
            ]);
        }

        $oiStmt = $pdo->prepare("
            INSERT INTO order_ingredients (id, transaction_id, item_id, item_name, unit, amount_used, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($allOrderIngredients as $oi) {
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
        foreach ($allWasteLogs as $wl) {
            $wlStmt->execute([
                $wl['waste_id'], $wl['transaction_id'], $wl['product_id'], $wl['product_name'],
                $wl['size_code'], $wl['size_label'], $wl['quantity'], $wl['item_id'],
                $wl['item_name'], $wl['unit'], $wl['amount_wasted'], $wl['cost_cents'],
                $wl['estimated_cost_php'], $wl['wasted_by_user_id'], $wl['reason'], $wl['wasted_at'],
            ]);
        }

        $wsStmt = $pdo->prepare("
            INSERT INTO waste_report_summary (
                summary_id, summary_date, summary_hour, period_type,
                total_events, total_items_wasted, total_cost_cents, total_income_loss_cents, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        foreach ($allSummaryRows as $ws) {
            $wsStmt->execute([
                $ws['summary_id'], $ws['summary_date'], $ws['summary_hour'], $ws['period_type'],
                $ws['total_events'], $ws['total_items_wasted'], $ws['total_cost_cents'], $ws['total_income_loss_cents'],
            ]);
        }

        $pdo->commit();
        echo "  [SUCCESS] Committed " . count($allTransactions) . " synthetic transactions & dependents.\n";
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, "ERROR during DB re-seed: " . $e->getMessage() . "\n");
        exit(1);
    }

    // Ensure MariaDB AUTO_INCREMENT counters sit strictly above max inserted PKs
    if (!db_is_pgsql($pdo)) {
        foreach ([
            ['transactions', 'transaction_id'],
            ['transaction_items', 'id'],
            ['order_ingredients', 'id'],
            ['waste_log', 'waste_id'],
            ['waste_report_summary', 'summary_id'],
        ] as [$tbl, $pk]) {
            $nextAi = ((int) $pdo->query("SELECT COALESCE(MAX(`{$pk}`), 0) FROM `{$tbl}`")->fetchColumn()) + 1;
            $pdo->exec("ALTER TABLE `{$tbl}` AUTO_INCREMENT = {$nextAi}");
        }
        echo "  [SUCCESS] Synchronized MariaDB AUTO_INCREMENT sequences.\n";
    }
}

// -----------------------------------------------------------------------------
// 9. Canonical SQL Dump Exports (MySQL/MariaDB + PostgreSQL from identical data)
// -----------------------------------------------------------------------------
function sql_lit(mixed $val): string
{
    if ($val === null) return 'NULL';
    if (is_int($val) || is_float($val)) return (string) $val;
    return "'" . str_replace("'", "''", (string) $val) . "'";
}

if (!$skipSqlDump) {
    $mysqlPath = __DIR__ . '/cafeflow_mock_data_realistic.sql';
    $pgPath    = __DIR__ . '/cafeflow_mock_data_realistic_postgres.sql';

    // 9a. MySQL / MariaDB SQL
    $fm = fopen($mysqlPath, 'wb');
    if ($fm) {
        fwrite($fm, "-- ============================================================================\n");
        fwrite($fm, "-- CafeFlow POS - 2026 Realistic Mock Dataset for DK Cafe (MySQL / MariaDB)\n");
        fwrite($fm, "-- Window: 2026-01-01 00:00:00 .. <= {$asOfCutoffTs} (Asia/Manila)\n");
        fwrite($fm, "-- Completed Orders: {$totalCompleted} | Gross: PHP " . number_format($totalCompletedRev, 2) . "\n");
        fwrite($fm, "-- Generated: " . date('Y-m-d H:i:s') . "\n");
        fwrite($fm, "-- ============================================================================\n\n");
        fwrite($fm, "SET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\nSET time_zone = '+08:00';\n\nSTART TRANSACTION;\n\n");
        fwrite($fm, "-- Safely clean ONLY synthetic rows (preserve genuine records)\n");
        fwrite($fm, "DELETE FROM `transaction_items` WHERE `transaction_id` IN (SELECT `transaction_id` FROM `transactions` WHERE `is_mock` = 1);\n");
        fwrite($fm, "DELETE FROM `order_ingredients` WHERE `transaction_id` IN (SELECT `transaction_id` FROM `transactions` WHERE `is_mock` = 1);\n");
        fwrite($fm, "DELETE FROM `waste_log` WHERE (`transaction_id` IS NULL AND `reason` LIKE '%[Mock]%') OR `transaction_id` IN (SELECT `transaction_id` FROM `transactions` WHERE `is_mock` = 1);\n");
        fwrite($fm, "DELETE FROM `transactions` WHERE `is_mock` = 1;\n");
        fwrite($fm, "DELETE FROM `waste_report_summary` WHERE `summary_id` >= 50001;\n\n");

        foreach (array_chunk($allTransactions, 200) as $chunk) {
            fwrite($fm, "INSERT INTO `transactions` (`transaction_id`, `cashier_user_id`, `total_amount`, `amount_paid`, `change_due`, `subtotal`, `tax`, `discount`, `discount_type`, `discount_rate`, `discount_id_no`, `discount_reason`, `status`, `cancelled_by_user_id`, `cancelled_at`, `cancellation_reason`, `payment_method`, `reference_number`, `idempotency_key`, `stock_deducted`, `is_mock`, `timestamp`) VALUES\n");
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
                    sql_lit($t['discount_type']),
                    number_format((float) $t['discount_rate'], 2, '.', ''),
                    sql_lit($t['discount_id_no']), sql_lit($t['discount_reason']),
                    sql_lit($t['status']),
                    $t['cancelled_by_user_id'] !== null ? (int) $t['cancelled_by_user_id'] : 'NULL',
                    sql_lit($t['cancelled_at']), sql_lit($t['cancellation_reason']),
                    sql_lit($t['payment_method']), sql_lit($t['reference_number']),
                    sql_lit($t['idempotency_key']), (int) $t['stock_deducted'], (int) $t['is_mock'], sql_lit($t['timestamp'])
                ]) . ')';
            }
            fwrite($fm, implode(",\n", $lines) . ";\n\n");
        }

        foreach (array_chunk($allTransactionItems, 250) as $chunk) {
            fwrite($fm, "INSERT INTO `transaction_items` (`id`, `transaction_id`, `product_id`, `product_name`, `quantity`, `unit_price`, `size_code`, `size_label`, `size_oz`) VALUES\n");
            $lines = [];
            foreach ($chunk as $ti) {
                $lines[] = '  (' . implode(', ', [
                    (int) $ti['id'], (int) $ti['transaction_id'], (int) $ti['product_id'],
                    sql_lit($ti['product_name']), (int) $ti['quantity'],
                    number_format((float) $ti['unit_price'], 2, '.', ''),
                    sql_lit($ti['size_code']), sql_lit($ti['size_label']),
                    $ti['size_oz'] !== null ? (int) $ti['size_oz'] : 'NULL'
                ]) . ')';
            }
            fwrite($fm, implode(",\n", $lines) . ";\n\n");
        }

        foreach (array_chunk($allOrderIngredients, 250) as $chunk) {
            fwrite($fm, "INSERT INTO `order_ingredients` (`id`, `transaction_id`, `item_id`, `item_name`, `unit`, `amount_used`, `created_at`) VALUES\n");
            $lines = [];
            foreach ($chunk as $oi) {
                $lines[] = '  (' . implode(', ', [
                    (int) $oi['id'], (int) $oi['transaction_id'], (int) $oi['item_id'],
                    sql_lit($oi['item_name']), sql_lit($oi['unit']),
                    number_format((float) $oi['amount_used'], 2, '.', ''),
                    sql_lit($oi['created_at'])
                ]) . ')';
            }
            fwrite($fm, implode(",\n", $lines) . ";\n\n");
        }

        foreach (array_chunk($allWasteLogs, 200) as $chunk) {
            fwrite($fm, "INSERT INTO `waste_log` (`waste_id`, `transaction_id`, `product_id`, `product_name`, `size_code`, `size_label`, `quantity`, `item_id`, `item_name`, `unit`, `amount_wasted`, `cost_cents`, `estimated_cost_php`, `wasted_by_user_id`, `reason`, `wasted_at`) VALUES\n");
            $lines = [];
            foreach ($chunk as $wl) {
                $lines[] = '  (' . implode(', ', [
                    (int) $wl['waste_id'],
                    $wl['transaction_id'] !== null ? (int) $wl['transaction_id'] : 'NULL',
                    $wl['product_id'] !== null ? (int) $wl['product_id'] : 'NULL',
                    sql_lit($wl['product_name']), sql_lit($wl['size_code']), sql_lit($wl['size_label']),
                    (int) $wl['quantity'], (int) $wl['item_id'], sql_lit($wl['item_name']), sql_lit($wl['unit']),
                    number_format((float) $wl['amount_wasted'], 2, '.', ''),
                    (int) $wl['cost_cents'],
                    number_format((float) $wl['estimated_cost_php'], 2, '.', ''),
                    (int) $wl['wasted_by_user_id'], sql_lit($wl['reason']), sql_lit($wl['wasted_at'])
                ]) . ')';
            }
            fwrite($fm, implode(",\n", $lines) . ";\n\n");
        }

        foreach (array_chunk($allSummaryRows, 200) as $chunk) {
            fwrite($fm, "INSERT INTO `waste_report_summary` (`summary_id`, `summary_date`, `summary_hour`, `period_type`, `total_events`, `total_items_wasted`, `total_cost_cents`, `total_income_loss_cents`) VALUES\n");
            $lines = [];
            foreach ($chunk as $ws) {
                $lines[] = '  (' . implode(', ', [
                    (int) $ws['summary_id'], sql_lit($ws['summary_date']), (int) $ws['summary_hour'],
                    sql_lit($ws['period_type']), (int) $ws['total_events'],
                    number_format((float) $ws['total_items_wasted'], 2, '.', ''),
                    (int) $ws['total_cost_cents'], (int) $ws['total_income_loss_cents']
                ]) . ')';
            }
            fwrite($fm, implode(",\n", $lines) . " ON DUPLICATE KEY UPDATE `total_events`=VALUES(`total_events`), `total_items_wasted`=VALUES(`total_items_wasted`), `total_cost_cents`=VALUES(`total_cost_cents`), `total_income_loss_cents`=VALUES(`total_income_loss_cents`);\n\n");
        }

        fwrite($fm, "COMMIT;\nSET FOREIGN_KEY_CHECKS = 1;\n");
        fclose($fm);
        echo "  - Wrote MySQL dump:    " . basename($mysqlPath) . " (" . number_format(filesize($mysqlPath) / 1024, 1) . " KB)\n";
    }

    // 9b. PostgreSQL (Supabase) Canonical SQL
    $fp = fopen($pgPath, 'wb');
    if ($fp) {
        fwrite($fp, "-- ============================================================================\n");
        fwrite($fp, "-- CafeFlow POS - 2026 Canonical Mock Dataset for DK Cafe (Supabase PostgreSQL)\n");
        fwrite($fp, "-- Window: 2026-01-01 00:00:00 .. <= {$asOfCutoffTs} (Asia/Manila)\n");
        fwrite($fp, "-- Completed Orders: {$totalCompleted} | Gross: PHP " . number_format($totalCompletedRev, 2) . "\n");
        fwrite($fp, "-- Generated: " . date('Y-m-d H:i:s') . "\n");
        fwrite($fp, "-- ============================================================================\n\n");
        fwrite($fp, "SET TIME ZONE 'Asia/Manila';\nBEGIN;\n\n");
        fwrite($fp, "-- Safely clean ONLY synthetic rows (preserve genuine is_mock = 0 records)\n");
        fwrite($fp, "DELETE FROM waste_log WHERE (transaction_id IS NULL AND reason LIKE '%[Mock]%') OR transaction_id IN (SELECT transaction_id FROM transactions WHERE is_mock = 1);\n");
        fwrite($fp, "DELETE FROM transactions WHERE is_mock = 1;\n");
        fwrite($fp, "DELETE FROM waste_report_summary;\n\n");

        foreach (array_chunk($allTransactions, 200) as $chunk) {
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
                    sql_lit($t['discount_type']),
                    number_format((float) $t['discount_rate'], 2, '.', ''),
                    sql_lit($t['discount_id_no']), sql_lit($t['discount_reason']),
                    sql_lit($t['status']),
                    $t['cancelled_by_user_id'] !== null ? (int) $t['cancelled_by_user_id'] : 'NULL',
                    sql_lit($t['cancelled_at']), sql_lit($t['cancellation_reason']),
                    sql_lit($t['payment_method']), sql_lit($t['reference_number']),
                    sql_lit($t['idempotency_key']), (int) $t['stock_deducted'], (int) $t['is_mock'], sql_lit($t['timestamp'])
                ]) . ')';
            }
            fwrite($fp, implode(",\n", $lines) . "\nON CONFLICT (transaction_id) DO NOTHING;\n\n");
        }

        foreach (array_chunk($allTransactionItems, 250) as $chunk) {
            fwrite($fp, "INSERT INTO transaction_items (id, transaction_id, product_id, product_name, quantity, unit_price, size_code, size_label, size_oz) VALUES\n");
            $lines = [];
            foreach ($chunk as $ti) {
                $lines[] = '  (' . implode(', ', [
                    (int) $ti['id'], (int) $ti['transaction_id'], (int) $ti['product_id'],
                    sql_lit($ti['product_name']), (int) $ti['quantity'],
                    number_format((float) $ti['unit_price'], 2, '.', ''),
                    sql_lit($ti['size_code']), sql_lit($ti['size_label']),
                    $ti['size_oz'] !== null ? (int) $ti['size_oz'] : 'NULL'
                ]) . ')';
            }
            fwrite($fp, implode(",\n", $lines) . "\nON CONFLICT (id) DO NOTHING;\n\n");
        }

        foreach (array_chunk($allOrderIngredients, 250) as $chunk) {
            fwrite($fp, "INSERT INTO order_ingredients (id, transaction_id, item_id, item_name, unit, amount_used, created_at) VALUES\n");
            $lines = [];
            foreach ($chunk as $oi) {
                $lines[] = '  (' . implode(', ', [
                    (int) $oi['id'], (int) $oi['transaction_id'], (int) $oi['item_id'],
                    sql_lit($oi['item_name']), sql_lit($oi['unit']),
                    number_format((float) $oi['amount_used'], 2, '.', ''),
                    sql_lit($oi['created_at'])
                ]) . ')';
            }
            fwrite($fp, implode(",\n", $lines) . "\nON CONFLICT (id) DO NOTHING;\n\n");
        }

        foreach (array_chunk($allWasteLogs, 200) as $chunk) {
            fwrite($fp, "INSERT INTO waste_log (waste_id, transaction_id, product_id, product_name, size_code, size_label, quantity, item_id, item_name, unit, amount_wasted, cost_cents, estimated_cost_php, wasted_by_user_id, reason, wasted_at) VALUES\n");
            $lines = [];
            foreach ($chunk as $wl) {
                $lines[] = '  (' . implode(', ', [
                    (int) $wl['waste_id'],
                    $wl['transaction_id'] !== null ? (int) $wl['transaction_id'] : 'NULL',
                    $wl['product_id'] !== null ? (int) $wl['product_id'] : 'NULL',
                    sql_lit($wl['product_name']), sql_lit($wl['size_code']), sql_lit($wl['size_label']),
                    (int) $wl['quantity'], (int) $wl['item_id'], sql_lit($wl['item_name']), sql_lit($wl['unit']),
                    number_format((float) $wl['amount_wasted'], 2, '.', ''),
                    (int) $wl['cost_cents'],
                    number_format((float) $wl['estimated_cost_php'], 2, '.', ''),
                    (int) $wl['wasted_by_user_id'], sql_lit($wl['reason']), sql_lit($wl['wasted_at'])
                ]) . ')';
            }
            fwrite($fp, implode(",\n", $lines) . "\nON CONFLICT (waste_id) DO NOTHING;\n\n");
        }

        foreach (array_chunk($allSummaryRows, 200) as $chunk) {
            fwrite($fp, "INSERT INTO waste_report_summary (summary_id, summary_date, summary_hour, period_type, total_events, total_items_wasted, total_cost_cents, total_income_loss_cents) VALUES\n");
            $lines = [];
            foreach ($chunk as $ws) {
                $lines[] = '  (' . implode(', ', [
                    (int) $ws['summary_id'], sql_lit($ws['summary_date']), (int) $ws['summary_hour'],
                    sql_lit($ws['period_type']), (int) $ws['total_events'],
                    number_format((float) $ws['total_items_wasted'], 2, '.', ''),
                    (int) $ws['total_cost_cents'], (int) $ws['total_income_loss_cents']
                ]) . ')';
            }
            fwrite($fp, implode(",\n", $lines) . "\nON CONFLICT (summary_date, summary_hour, period_type) DO UPDATE SET total_events = EXCLUDED.total_events, total_items_wasted = EXCLUDED.total_items_wasted, total_cost_cents = EXCLUDED.total_cost_cents, total_income_loss_cents = EXCLUDED.total_income_loss_cents;\n\n");
        }

        fwrite($fp, "-- Synchronize PostgreSQL Identity Sequences\n");
        foreach ([
            ['transactions', 'transaction_id'],
            ['transaction_items', 'id'],
            ['order_ingredients', 'id'],
            ['waste_log', 'waste_id'],
            ['waste_report_summary', 'summary_id'],
        ] as [$tbl, $pk]) {
            fwrite($fp, "SELECT setval(pg_get_serial_sequence('{$tbl}', '{$pk}'), COALESCE((SELECT MAX({$pk}) FROM {$tbl}), 1), (SELECT COUNT(*) > 0 FROM {$tbl}));\n");
        }
        fwrite($fp, "\nCOMMIT;\n");
        fclose($fp);
        echo "  - Wrote Postgres dump: " . basename($pgPath) . " (" . number_format(filesize($pgPath) / 1024, 1) . " KB)\n";
    }
}

echo "\nDone.\n";
exit(0);
