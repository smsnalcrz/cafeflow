<?php
/**
 * CafeFlow - Manual Waste Entry API
 *
 * POST api/manual_waste.php
 *
 * Body: {
 *   "item_id": 14,                      // optional, if selecting an existing raw inventory supply
 *   "item_name": "Full Cream Milk",     // required, max 100 chars
 *   "unit": "ml",                       // required: g | ml | pcs | pc
 *   "amount_wasted": 500.00,            // required, > 0
 *   "cost_php": 45.00,                  // optional, if omitted or 0 estimated automatically
 *   "deduct_inventory": true,           // optional, default true if item_id/match exists
 *   "quantity": 1,                      // optional, default 1
 *   "reason": "Spilled during rush"     // optional, defaults to 'Manual waste entry'
 * }
 *
 * Records uncontrollable waste (expired ingredients, breakage, spills, etc.)
 * that is NOT tied to a customer transaction. If matched to a stock item,
 * automatically deducts inventory stock and maintains live audit consistency.
 *
 * RBAC: Accessible to Barista and Manager roles.
 */
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/recipe_engine.php';

// RBAC: Both baristas and managers can log manual waste
$user = require_role(['barista', 'manager']);
$userId = (int) $user['user_id'];
$userName = $user['full_name'] ?? $user['username'] ?? 'Staff';

require_method('POST');

$body = read_json();

$csrf = $body['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
if (!validate_csrf_token($csrf)) {
    fail(403, 'CSRF security token invalid or missing.');
}

$rawItemName = cf_str($body['item_name'] ?? null);
$itemName = $rawItemName !== null ? trim($rawItemName) : '';
if ($itemName === '' || strlen($itemName) > 100) {
    fail(422, 'Please enter the material or supply name (1 to 100 characters).');
}

$rawUnitInput = array_key_exists('unit', $body) && $body['unit'] !== null ? cf_str($body['unit']) : 'pcs';
if ($rawUnitInput === null || trim($rawUnitInput) === '') {
    fail(422, 'Unit is required. Please select a valid unit measure.');
}
$unit = normalize_inventory_unit(trim($rawUnitInput));
$validUnits = ['g', 'kg', 'ml', 'l', 'pcs', 'shots', 'sack', 'packs', 'bottles', 'cans', 'cups', 'boxes'];
if (!in_array($unit, $validUnits, true)) {
    fail(422, 'Invalid unit. Please select a valid unit measure (g, kg, ml, L, pcs, sack).');
}
$unitDisplay = ($unit === 'l') ? 'L' : $unit;

$amount = as_decimal($body['amount_wasted'] ?? null, 0.01, 999999.99);
if ($amount === null) {
    fail(422, 'Please enter a valid amount wasted (0.01 to 999,999.99).');
}
$amountFloat = (float) $amount;

$costFloat = 0.0;
$hasExplicitCost = array_key_exists('cost_php', $body) && $body['cost_php'] !== null && $body['cost_php'] !== '';
if ($hasExplicitCost) {
    $costInput = as_decimal($body['cost_php'], 0.01, 999999.99);
    if ($costInput === null) {
        fail(422, 'Estimated cost must be a valid positive amount (₱0.01 to ₱999,999.99).');
    }
    $costFloat = (float) $costInput;
}

$rawReason = array_key_exists('reason', $body) && $body['reason'] !== null ? cf_str($body['reason']) : '';
if ($rawReason === null) {
    fail(422, 'Invalid reason format.');
}
$reason = trim($rawReason);
if ($reason === '') {
    $reason = 'Manual waste entry';
}
if (strlen($reason) > 255) {
    fail(422, 'Reason must not exceed 255 characters.');
}

$quantity = 1;
if (array_key_exists('quantity', $body) && $body['quantity'] !== null && $body['quantity'] !== '') {
    $q = as_int($body['quantity'], 1, 999);
    if ($q === null) {
        fail(422, 'Quantity must be a whole number between 1 and 999.');
    }
    $quantity = $q;
}

$reqItemId = null;
$hasExplicitItemId = array_key_exists('item_id', $body) && $body['item_id'] !== null && $body['item_id'] !== '';
if ($hasExplicitItemId) {
    $reqItemId = as_int($body['item_id'], 1, 4294967295);
    if ($reqItemId === null) {
        fail(422, 'Invalid inventory item ID.');
    }
}

$deductStock = true;
if (array_key_exists('deduct_inventory', $body) && $body['deduct_inventory'] !== null) {
    $parsedDeduct = cf_bool($body['deduct_inventory']);
    if ($parsedDeduct === null) {
        fail(422, 'Invalid deduct_inventory flag.');
    }
    $deductStock = $parsedDeduct;
}

$pdo = db();
$pdo->beginTransaction();
try {
    // Check if the item corresponds to an inventory stock supply
    $matchedItem = null;
    if ($reqItemId !== null) {
        $invCheck = $pdo->prepare('SELECT item_id, name, unit_measure, current_stock, is_active FROM inventory WHERE item_id = ? FOR UPDATE');
        $invCheck->execute([$reqItemId]);
        $matchedItem = $invCheck->fetch();
        if (!$matchedItem) {
            fail(404, "Selected inventory supply #{$reqItemId} was not found.");
        }
        if ((int) ($matchedItem['is_active'] ?? 1) !== 1) {
            fail(422, "Selected inventory supply \"{$matchedItem['name']}\" is inactive and cannot be deducted.");
        }
    }
    if (!$matchedItem) {
        $invCheck = $pdo->prepare('SELECT item_id, name, unit_measure, current_stock FROM inventory WHERE LOWER(name) = LOWER(?) AND is_active = 1 LIMIT 1 FOR UPDATE');
        $invCheck->execute([$itemName]);
        $matchedItem = $invCheck->fetch();
    }

    $matchedItemId = null;
    $inventoryDeducted = false;
    $newStock = null;

    if ($matchedItem) {
        $matchedItemId = (int) $matchedItem['item_id'];
        $itemName = $matchedItem['name'];
        $invUnit = (string) $matchedItem['unit_measure'];
        $converted = convert_inventory_amount($amountFloat, $unit, $invUnit);
        if ($converted === null) {
            fail(422, "Unit mismatch for supply \"$itemName\": Inventory is tracked in '$invUnit', but '$unitDisplay' was entered. Please enter a compatible unit.");
        }
        $amountFloat = $converted;
        $unit = $invUnit;
    } else {
        $unit = $unitDisplay;
    }

    // Auto-estimate ingredient cost after canonical item name and unit resolution
    if (!$hasExplicitCost) {
        $estCents = estimate_ingredient_cost_cents($itemName, $unit, $amountFloat);
        $costFloat = round($estCents / 100, 2);
        if ($costFloat <= 0.0) {
            $costFloat = 1.00; // Minimum fallback ₱1.00 when omitted
        }
    }
    $costCents = (int) round($costFloat * 100);

    if ($matchedItem && $deductStock) {
        $availStock = (float) $matchedItem['current_stock'];
        if ($amountFloat > $availStock + 1e-6) {
            fail(422, sprintf(
                'Cannot log %.2f %s of waste for "%s": only %.2f %s currently available in stock.',
                $amountFloat,
                $unit,
                $itemName,
                $availStock,
                $unit
            ));
        }
        $deductStmt = $pdo->prepare('
            UPDATE inventory
               SET current_stock = current_stock - ?
             WHERE item_id = ? AND current_stock >= ?
        ');
        $deductStmt->execute([$amountFloat, $matchedItemId, $amountFloat]);
        if ($deductStmt->rowCount() === 0) {
            fail(409, "Concurrent update: insufficient stock remaining for \"{$itemName}\".");
        }
        $inventoryDeducted = true;
        $newStock = max(0.0, $availStock - $amountFloat);
    }

    $nowExpr = db_now_expr($pdo);
    $stmt = $pdo->prepare("
        INSERT INTO waste_log (
            transaction_id, product_id, product_name, size_code, size_label,
            quantity, item_id, item_name, unit, amount_wasted,
            cost_cents, estimated_cost_php, wasted_by_user_id, reason, wasted_at
        ) VALUES (
            NULL, NULL, NULL, NULL, NULL,
            ?, ?, ?, ?, ?,
            ?, ?, ?, ?, {$nowExpr}
        )
    ");
    $stmt->execute([
        $quantity,
        $matchedItemId,
        $itemName,
        $unit,
        $amountFloat,
        $costCents,
        round($costCents / 100, 2),
        $userId,
        $reason,
    ]);

    // Update hourly and daily pre-aggregated summary
    waste_increment_summary($pdo, $amountFloat, $costCents, 0);

    $pdo->commit();

    audit_log(
        'inventory',
        'waste_manual',
        "Recorded manual waste: " . number_format($amountFloat, 2) . " {$unit} of {$itemName} (" . $reason . ")",
        'inventory',
        $matchedItemId !== null ? (string)$matchedItemId : null,
        [
            'item_id'            => $matchedItemId,
            'item_name'          => $itemName,
            'amount'             => $amountFloat,
            'unit'               => $unit,
            'cost_php'           => round($costCents / 100, 2),
            'reason'             => $reason,
            'inventory_deducted' => $inventoryDeducted
        ],
        $pdo,
        $user
    );
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $e;
}

send_json([
    'success'            => true,
    'message'            => $inventoryDeducted
        ? sprintf('Manual waste recorded: %s %s deducted from "%s" stock.', number_format($amountFloat, 2), $unit, $itemName)
        : 'Manual waste entry recorded successfully.',
    'inventory_deducted' => $inventoryDeducted,
    'remaining_stock'    => $newStock !== null ? round($newStock, 2) : null,
    'waste_entry'        => [
        'item_id'            => $matchedItemId,
        'item_name'          => $itemName,
        'unit'               => $unit,
        'amount_wasted'      => $amountFloat,
        'formatted_amount'   => number_format($amountFloat, 2) . ' ' . $unit,
        'estimated_cost_php' => round($costCents / 100, 2),
        'formatted_cost'     => '₱' . number_format(round($costCents / 100, 2), 2),
        'reason'             => $reason,
        'wasted_by'          => $userName,
        'wasted_at'          => date('M j, Y h:i A'),
    ],
]);
