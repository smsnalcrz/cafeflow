<?php
/**
 * CafeFlow - MariaDB/MySQL to Supabase PostgreSQL Data Exporter
 *
 * Exports existing local MariaDB records into a clean PostgreSQL-compatible
 * SQL seed script with proper quoting, ON CONFLICT DO NOTHING idempotency,
 * optional Supabase Storage URL rewriting, and IDENTITY sequence resets.
 *
 * Usage:
 *   php tools/export_postgres_seed.php
 *   php tools/export_postgres_seed.php --output=tmp/supabase_seed.sql --clean-ledger
 *   php tools/export_postgres_seed.php --supabase-url=https://xxx.supabase.co
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../core/db.php';

$options = getopt('', ['output::', 'clean-ledger', 'supabase-url::', 'bucket::']);
$outPath = is_string($options['output'] ?? null) && $options['output'] !== ''
    ? $options['output']
    : (__DIR__ . '/../tmp/supabase_data_seed.sql');
$cleanLedger = isset($options['clean-ledger']);
$supabaseUrl = rtrim((string) ($options['supabase-url'] ?? getenv('SUPABASE_URL') ?: ''), '/');
$bucket = trim((string) ($options['bucket'] ?? getenv('SUPABASE_STORAGE_BUCKET') ?: 'product-images'), '/');

$pdo = db();
if (db_is_pgsql($pdo)) {
    fwrite(STDERR, "ERROR: export_postgres_seed.php must connect to your source MariaDB/MySQL database.\n");
    exit(1);
}

$outDir = dirname($outPath);
if (!is_dir($outDir) && !mkdir($outDir, 0755, true) && !is_dir($outDir)) {
    fwrite(STDERR, "ERROR: Cannot create output directory {$outDir}\n");
    exit(1);
}

$fh = fopen($outPath, 'wb');
if (!$fh) {
    fwrite(STDERR, "ERROR: Cannot open {$outPath} for writing.\n");
    exit(1);
}

/**
 * Format a PHP scalar/null value as a safe PostgreSQL SQL literal.
 */
function pg_literal(mixed $val): string
{
    if ($val === null) {
        return 'NULL';
    }
    if (is_int($val) || is_float($val)) {
        return (string) $val;
    }
    $s = (string) $val;
    // Escape single quotes and normalize backslashes safely via standard literal
    if (str_contains($s, "\0")) {
        $s = str_replace("\0", '', $s);
    }
    return "'" . str_replace("'", "''", $s) . "'";
}

/**
 * Check whether table exists in the current MariaDB schema.
 */
function source_table_exists(PDO $pdo, string $table): bool
{
    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $st->execute([$table]);
    return (int) $st->fetchColumn() > 0;
}

fwrite($fh, "-- ============================================================\n");
fwrite($fh, "-- CafeFlow PostgreSQL Data Export (" . date('Y-m-d H:i:s') . " Asia/Manila)\n");
fwrite($fh, "-- Target: Supabase PostgreSQL 15+ (import AFTER database/schema_postgres.sql)\n");
fwrite($fh, "-- ============================================================\n\n");
fwrite($fh, "SET TIME ZONE 'Asia/Manila';\nBEGIN;\n\n");

// Dependency-ordered export list
$tables = [
    ['name' => 'inventory',            'pk' => 'item_id',        'seq' => true],
    ['name' => 'menu_products',        'pk' => 'product_id',     'seq' => true],
    ['name' => 'product_size_prices',  'pk' => 'id',             'seq' => true],
    ['name' => 'product_ingredients',  'pk' => 'id',             'seq' => true],
    ['name' => 'users',                'pk' => 'user_id',        'seq' => true],
];

if (!$cleanLedger) {
    array_push(
        $tables,
        ['name' => 'transactions',         'pk' => 'transaction_id', 'seq' => true],
        ['name' => 'transaction_items',    'pk' => 'id',             'seq' => true],
        ['name' => 'order_ingredients',    'pk' => 'id',             'seq' => true],
        ['name' => 'waste_log',            'pk' => 'waste_id',       'seq' => true],
        ['name' => 'waste_report_summary', 'pk' => 'summary_id',     'seq' => true],
        ['name' => 'user_sessions',        'pk' => 'session_id',     'seq' => false],
        ['name' => 'audit_logs',           'pk' => 'log_id',         'seq' => true],
        ['name' => 'security_audit_log',   'pk' => 'audit_id',       'seq' => true]
    );
}

$summary = [];
foreach ($tables as $tMeta) {
    $table = $tMeta['name'];
    $pk = $tMeta['pk'];
    if (!source_table_exists($pdo, $table)) {
        continue;
    }

    $stmt = $pdo->query("SELECT * FROM `{$table}` ORDER BY `{$pk}` ASC");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $count = count($rows);
    $summary[$table] = $count;

    if ($count === 0) {
        fwrite($fh, "-- {$table}: 0 rows\n\n");
        continue;
    }

    $cols = array_keys($rows[0]);
    $quotedCols = implode(', ', array_map(
        static fn(string $c): string => $c === 'timestamp' ? '"timestamp"' : $c,
        $cols
    ));

    fwrite($fh, "-- {$table}: {$count} row(s)\n");
    $chunkSize = 250;
    for ($offset = 0; $offset < $count; $offset += $chunkSize) {
        $batch = array_slice($rows, $offset, $chunkSize);
        $valueLines = [];
        foreach ($batch as $row) {
            if ($table === 'menu_products' && $supabaseUrl !== '' && !empty($row['image_url']) && str_starts_with((string) $row['image_url'], 'uploads/products/')) {
                $row['image_url'] = $supabaseUrl . '/storage/v1/object/public/' . $bucket . '/' . basename((string) $row['image_url']);
            }
            if ($table === 'audit_logs' && array_key_exists('metadata_json', $row) && $row['metadata_json'] !== null) {
                $decodedMeta = json_decode((string) $row['metadata_json'], true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $row['metadata_json'] = null;
                }
            }
            if ($table === 'user_sessions') {
                if (!in_array((string) ($row['auth_method'] ?? ''), ['password', 'password_2fa', 'direct_2fa', 'remember_me', 'password_remembered_device'], true)) {
                    $row['auth_method'] = 'password';
                }
                if (isset($row['logout_reason']) && !in_array((string) $row['logout_reason'], ['user_logout', 'timeout', 'revoked', 'session_expired'], true)) {
                    $row['logout_reason'] = null;
                }
            }
            $vals = [];
            foreach ($cols as $c) {
                $vals[] = pg_literal($row[$c]);
            }
            $valueLines[] = '  (' . implode(', ', $vals) . ')';
        }
        fwrite(
            $fh,
            "INSERT INTO {$table} ({$quotedCols}) VALUES\n"
            . implode(",\n", $valueLines)
            . "\nON CONFLICT DO NOTHING;\n\n"
        );
    }
}

fwrite($fh, "-- Sequence Synchronization\n");
foreach ($tables as $tMeta) {
    if (!$tMeta['seq'] || empty($summary[$tMeta['name']])) {
        continue;
    }
    $t = $tMeta['name'];
    $pk = $tMeta['pk'];
    fwrite(
        $fh,
        "SELECT setval(pg_get_serial_sequence('{$t}', '{$pk}'), COALESCE((SELECT MAX({$pk}) FROM {$t}), 1), (SELECT COUNT(*) > 0 FROM {$t}));\n"
    );
}

fwrite($fh, "\nCOMMIT;\n");
fclose($fh);

echo "Exported PostgreSQL seed file to: {$outPath}\n";
foreach ($summary as $t => $cnt) {
    echo sprintf("  %-24s %d rows\n", $t, $cnt);
}
