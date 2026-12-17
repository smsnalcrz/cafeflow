<?php
/**
 * CafeFlow Database Migration Tool (Task 30)
 * Separates runtime schema changes from ordinary web requests.
 * 
 * Usage:
 *   php tools/migrate.php
 */
define('RUN_MIGRATIONS_ON_BOOT', true);
require_once __DIR__ . '/../core/db.php';

echo "======================================================\n";
echo "   CAFEFLOW DATABASE MIGRATION RUNNER                 \n";
echo "======================================================\n\n";

$pdo = db();
echo "[1/2] Verifying core schema and legacy columns via ensure_schema()...\n";
ensure_schema($pdo);
echo " [OK] Core schema verified.\n\n";

echo "[2/2] Checking versioned SQL migrations in database/migrations/...\n";
$isPgsql = db_is_pgsql($pdo);
$migrationsDir = $isPgsql
    ? (__DIR__ . '/../database/migrations/postgres')
    : (__DIR__ . '/../database/migrations');
$hasError = false;
if (is_dir($migrationsDir)) {
    $files = glob($migrationsDir . '/*.sql') ?: [];
    sort($files);
    foreach ($files as $f) {
        $basename = basename($f);
        echo " Applying {$basename}... ";
        $sql = file_get_contents($f);
        if ($sql === false) {
            fwrite(STDERR, "[ERROR: Unable to read {$basename}]\n");
            $hasError = true;
            continue;
        }
        try {
            if (str_starts_with($basename, '007_')) {
                $dupStmt = $pdo->query("
                    SELECT reference_number, COUNT(*) AS cnt
                      FROM transactions
                     WHERE reference_number IS NOT NULL
                       AND status IN ('Pending', 'Completed')
                     GROUP BY reference_number
                    HAVING COUNT(*) > 1
                     LIMIT 5
                ");
                $dups = $dupStmt ? $dupStmt->fetchAll(PDO::FETCH_ASSOC) : [];
                if (!empty($dups)) {
                    $sample = implode(', ', array_map(static fn($r) => "{$r['reference_number']} (x{$r['cnt']})", $dups));
                    throw new RuntimeException("Duplicate active reference_number rows exist in transactions: {$sample}");
                }
            }
            $pdo->exec($sql);
            echo "[OK]\n";
        } catch (Throwable $e) {
            fwrite(STDERR, "[ERROR: " . $e->getMessage() . "]\n");
            $hasError = true;
        }
    }
} else {
    echo " No migrations directory found for driver (" . db_driver($pdo) . ").\n";
}

if ($hasError) {
    fwrite(STDERR, "\nMigration failed. Resolve the error above before deploying.\n");
    exit(1);
}

echo "\nMigration process completed successfully.\n";
