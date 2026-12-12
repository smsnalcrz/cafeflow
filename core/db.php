<?php
/**
 * CafeFlow - shared bootstrap: PDO connection (MySQL/MariaDB & Supabase PostgreSQL),
 * SQL dialect portability helpers, JSON helpers, and input validation.
 */

// Lightweight .env loader (does not override existing OS/server environment variables)
(static function (): void {
    $envPath = dirname(__DIR__) . '/.env';
    if (!is_file($envPath) || !is_readable($envPath)) {
        return;
    }
    $lines = @file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return;
    }
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }
        $eqPos = strpos($trimmed, '=');
        if ($eqPos === false) {
            continue;
        }
        $key = trim(substr($trimmed, 0, $eqPos));
        if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
            continue;
        }
        $val = trim(substr($trimmed, $eqPos + 1));
        if (strlen($val) >= 2 && (($val[0] === '"' && $val[strlen($val) - 1] === '"') || ($val[0] === "'" && $val[strlen($val) - 1] === "'"))) {
            $val = substr($val, 1, -1);
        }
        if (getenv($key) === false && !isset($_ENV[$key]) && !isset($_SERVER[$key])) {
            $_ENV[$key] = $val;
            $_SERVER[$key] = $val;
            @putenv("{$key}={$val}");
        }
    }
})();

if (!function_exists('env_value')) {
    function env_value(string $name, ?string $default = null): ?string
    {
        $v = getenv($name);
        if ($v !== false && $v !== '') {
            return $v;
        }
        if (isset($_ENV[$name]) && is_string($_ENV[$name]) && $_ENV[$name] !== '') {
            return $_ENV[$name];
        }
        if (isset($_SERVER[$name]) && is_string($_SERVER[$name]) && $_SERVER[$name] !== '') {
            return $_SERVER[$name];
        }
        return $default;
    }
}

if (!function_exists('is_serverless_runtime')) {
    function is_serverless_runtime(): bool
    {
        return env_value('VERCEL') !== null
            || env_value('VERCEL_ENV') !== null
            || env_value('AWS_LAMBDA_FUNCTION_NAME') !== null;
    }
}

if (!function_exists('is_trusted_proxy')) {
    function is_trusted_proxy(): bool
    {
        if (is_serverless_runtime()) {
            return true;
        }
        $trusted = trim((string) env_value('TRUSTED_PROXIES', ''));
        if ($trusted === '') {
            return false;
        }
        $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($remote === '') {
            return false;
        }
        $allowlist = array_filter(array_map('trim', explode(',', $trusted)));
        return in_array('*', $allowlist, true) || in_array($remote, $allowlist, true);
    }
}

if (!function_exists('db_configured_driver')) {
    function db_configured_driver(): string
    {
        $explicit = strtolower(trim((string) env_value('DB_DRIVER', '')));
        if (in_array($explicit, ['pgsql', 'postgres', 'postgresql'], true)) {
            return 'pgsql';
        }
        if ($explicit === 'mysql') {
            return 'mysql';
        }
        $dbUrl = (string) (env_value('DATABASE_URL') ?? env_value('SUPABASE_DB_URL') ?? env_value('DB_URL') ?? '');
        if (preg_match('/^postgres(?:ql)?:\/\//i', $dbUrl)) {
            return 'pgsql';
        }
        return 'mysql';
    }
}

if (!defined('DB_DRIVER')) define('DB_DRIVER', db_configured_driver());
if (!defined('DB_HOST')) define('DB_HOST', env_value('DB_HOST', '127.0.0.1'));
if (!defined('DB_PORT')) {
    $envPort = env_value('DB_PORT');
    $portCacheFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cafeflow_db_port.cache';
    $cachedPort = ($envPort === null && DB_DRIVER === 'mysql' && !is_serverless_runtime() && is_file($portCacheFile))
        ? trim((string) @file_get_contents($portCacheFile))
        : '';
    $defaultPort = DB_DRIVER === 'pgsql' ? '6543' : '3307';
    $resolvedPort = $envPort !== null
        ? $envPort
        : (in_array($cachedPort, ['3306', '3307'], true) ? $cachedPort : $defaultPort);
    define('DB_PORT', $resolvedPort);
}
if (!defined('DB_NAME')) define('DB_NAME', env_value('DB_NAME', DB_DRIVER === 'pgsql' ? 'postgres' : 'cafeflow'));
if (!defined('DB_USER')) define('DB_USER', env_value('DB_USER', DB_DRIVER === 'pgsql' ? 'postgres' : 'root'));
if (!defined('DB_PASS')) {
    $envPass = getenv('DB_PASS');
    if ($envPass === false && isset($_ENV['DB_PASS'])) {
        $envPass = (string) $_ENV['DB_PASS'];
    }
    define('DB_PASS', $envPass !== false ? (string) $envPass : ''); // XAMPP default: empty password
}

date_default_timezone_set('Asia/Manila');
ini_set('display_errors', '0');  // PHP warnings must never corrupt a JSON reply
ini_set('log_errors', '1');

if (!class_exists('ApiError')) {
    /** An error that is safe to show to the cashier (message + HTTP status). */
    class ApiError extends RuntimeException
    {
    }
}

if (!function_exists('ensure_schema')) {
    function ensure_schema(PDO $pdo): void
    {
        if (db_is_pgsql($pdo)) {
            // PostgreSQL DDL is managed via database/schema_postgres.sql (not runtime SHOW COLUMNS)
            return;
        }
        require_once __DIR__ . '/schema_migrations.php';
        run_schema_migrations($pdo);
    }
}

if (!function_exists('asset_url')) {
    /**
     * Generates a cache-busted relative URL for CSS/JS assets based on filemtime().
     */
    function asset_url(string $relativePath): string
    {
        $fullPath = dirname(__DIR__) . '/' . ltrim($relativePath, '/');
        $ver = @filemtime($fullPath) ?: time();
        return $relativePath . '?v=' . $ver;
    }
}

if (!function_exists('db_build_pgsql_connection')) {
    /**
     * Resolves PDO pgsql DSN, credentials, and pooler flags from DATABASE_URL or discrete DB_* env vars.
     *
     * @return array{dsn: string, user: string, pass: string, port: int}
     */
    function db_build_pgsql_connection(): array
    {
        $url = env_value('DATABASE_URL') ?? env_value('SUPABASE_DB_URL') ?? env_value('DB_URL');
        $host = DB_HOST;
        $port = (int) DB_PORT;
        $dbname = DB_NAME;
        $user = DB_USER;
        $pass = DB_PASS;
        $sslMode = env_value('DB_SSLMODE');

        if ($url !== null && preg_match('/^postgres(?:ql)?:\/\//i', $url)) {
            $parts = parse_url($url);
            if (is_array($parts)) {
                $host = $parts['host'] ?? $host;
                $port = isset($parts['port']) ? (int) $parts['port'] : 5432;
                $dbname = isset($parts['path']) && $parts['path'] !== '/' ? ltrim($parts['path'], '/') : $dbname;
                $user = isset($parts['user']) ? rawurldecode($parts['user']) : $user;
                $pass = isset($parts['pass']) ? rawurldecode($parts['pass']) : $pass;
                if (!empty($parts['query'])) {
                    parse_str($parts['query'], $q);
                    if (!empty($q['sslmode']) && is_string($q['sslmode'])) {
                        $sslMode = $q['sslmode'];
                    }
                }
            }
        }

        if ($sslMode === null || $sslMode === '') {
            $sslMode = in_array($host, ['127.0.0.1', 'localhost', '::1'], true) ? 'prefer' : 'require';
        }

        $dsn = "pgsql:host={$host};port={$port};dbname={$dbname};sslmode={$sslMode}";
        return [
            'dsn'  => $dsn,
            'user' => $user,
            'pass' => $pass,
            'port' => $port,
        ];
    }
}

if (!function_exists('db')) {
    function db(): PDO
    {
        static $pdo = null;
        if ($pdo === null) {
            if (db_configured_driver() === 'pgsql') {
                $pg = db_build_pgsql_connection();
                $emulateEnv = env_value('DB_EMULATE_PREPARES');
                // Supavisor Transaction Pooler (port 6543) works reliably with emulated prepares
                $emulate = $emulateEnv !== null
                    ? filter_var($emulateEnv, FILTER_VALIDATE_BOOLEAN)
                    : ($pg['port'] === 6543);

                $options = [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => $emulate,
                ];

                $pdo = new PDO($pg['dsn'], $pg['user'], $pg['pass'], $options);
                $pdo->exec("SET TIME ZONE 'Asia/Manila'");
                return $pdo;
            }

            $configuredPort = defined('DB_PORT') ? (int) DB_PORT : 3307;
            $portsToTry = array_values(array_unique(array_filter([$configuredPort, 3307, 3306])));

            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];

            $lastException = null;
            $connectedPort = null;
            foreach ($portsToTry as $port) {
                try {
                    $dsn = 'mysql:host=' . DB_HOST . ';port=' . $port . ';dbname=' . DB_NAME . ';charset=utf8mb4';
                    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
                    $connectedPort = $port;
                    break;
                } catch (PDOException $e) {
                    $lastException = $e;
                    // If connection refused (code 2002 / wrong port), try next candidate port
                    if ($e->getCode() === 2002 || str_contains($e->getMessage(), '2002')) {
                        continue;
                    }
                    throw $e;
                }
            }

            if ($pdo === null) {
                throw $lastException;
            }

            if (!is_serverless_runtime() && $connectedPort !== null && (string) $connectedPort !== (string) $configuredPort) {
                @file_put_contents(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cafeflow_db_port.cache', (string) $connectedPort);
            }

            $pdo->exec("SET time_zone = '+08:00'");
            // Separate runtime schema changes from ordinary web requests.
            // DDL migrations only run during CLI commands (migrations/testing) or when explicitly enabled.
            if (php_sapi_name() === 'cli' || defined('RUN_MIGRATIONS_ON_BOOT')) {
                ensure_schema($pdo);
            }
        }
        return $pdo;
    }
}

// =============================================================================
// Cross-Database SQL Dialect & Request Helpers (MySQL/MariaDB <-> PostgreSQL)
// =============================================================================

if (!function_exists('db_driver')) {
    function db_driver(?PDO $pdo = null): string
    {
        if ($pdo !== null) {
            $name = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            if ($name === 'pgsql') {
                return 'pgsql';
            }
            if ($name !== '') {
                return $name;
            }
        }
        return db_configured_driver();
    }
}

if (!function_exists('db_is_pgsql')) {
    function db_is_pgsql(?PDO $pdo = null): bool
    {
        return db_driver($pdo) === 'pgsql';
    }
}

if (!function_exists('db_qi')) {
    function db_qi(PDO $pdo, string $identifier): string
    {
        return db_is_pgsql($pdo) ? "\"{$identifier}\"" : "`{$identifier}`";
    }
}

if (!function_exists('db_now_expr')) {
    function db_now_expr(PDO $pdo, bool $millis = false): string
    {
        if ($millis) {
            return 'CURRENT_TIMESTAMP(3)';
        }
        return db_is_pgsql($pdo) ? 'CURRENT_TIMESTAMP(0)' : 'NOW()';
    }
}

if (!function_exists('db_date_expr')) {
    function db_date_expr(PDO $pdo, string $expr): string
    {
        return db_is_pgsql($pdo) ? "CAST({$expr} AS DATE)" : "DATE({$expr})";
    }
}

if (!function_exists('db_year_expr')) {
    function db_year_expr(PDO $pdo, string $expr): string
    {
        return db_is_pgsql($pdo) ? "CAST(EXTRACT(YEAR FROM {$expr}) AS INTEGER)" : "YEAR({$expr})";
    }
}

if (!function_exists('db_month_expr')) {
    function db_month_expr(PDO $pdo, string $expr): string
    {
        return db_is_pgsql($pdo) ? "CAST(EXTRACT(MONTH FROM {$expr}) AS INTEGER)" : "MONTH({$expr})";
    }
}

if (!function_exists('db_day_expr')) {
    function db_day_expr(PDO $pdo, string $expr): string
    {
        return db_is_pgsql($pdo) ? "CAST(EXTRACT(DAY FROM {$expr}) AS INTEGER)" : "DAY({$expr})";
    }
}

if (!function_exists('db_hour_expr')) {
    function db_hour_expr(PDO $pdo, string $expr): string
    {
        return db_is_pgsql($pdo) ? "CAST(EXTRACT(HOUR FROM {$expr}) AS INTEGER)" : "HOUR({$expr})";
    }
}

if (!function_exists('db_current_hour_expr')) {
    function db_current_hour_expr(PDO $pdo): string
    {
        return db_is_pgsql($pdo) ? 'CAST(EXTRACT(HOUR FROM CURRENT_TIMESTAMP) AS SMALLINT)' : 'HOUR(NOW())';
    }
}

if (!function_exists('db_dow_zero_expr')) {
    function db_dow_zero_expr(PDO $pdo, string $expr): string
    {
        return db_is_pgsql($pdo) ? "CAST(EXTRACT(DOW FROM {$expr}) AS INTEGER)" : "(DAYOFWEEK({$expr}) - 1)";
    }
}

if (!function_exists('db_ym_expr')) {
    function db_ym_expr(PDO $pdo, string $expr): string
    {
        return db_is_pgsql($pdo) ? "TO_CHAR({$expr}, 'YYYY-MM')" : "DATE_FORMAT({$expr}, '%Y-%m')";
    }
}

if (!function_exists('db_month_abbr_expr')) {
    function db_month_abbr_expr(PDO $pdo, string $expr): string
    {
        return db_is_pgsql($pdo) ? "TO_CHAR({$expr}, 'Mon')" : "DATE_FORMAT({$expr}, '%b')";
    }
}

if (!function_exists('db_month_full_expr')) {
    function db_month_full_expr(PDO $pdo, string $expr): string
    {
        return db_is_pgsql($pdo) ? "TRIM(TO_CHAR({$expr}, 'Month'))" : "DATE_FORMAT({$expr}, '%M')";
    }
}

if (!function_exists('db_diff_seconds_expr')) {
    function db_diff_seconds_expr(PDO $pdo, string $startExpr, string $endExpr): string
    {
        return db_is_pgsql($pdo)
            ? "CAST(EXTRACT(EPOCH FROM ({$endExpr} - {$startExpr})) AS BIGINT)"
            : "TIMESTAMPDIFF(SECOND, {$startExpr}, {$endExpr})";
    }
}

if (!function_exists('db_ago_expr')) {
    function db_ago_expr(PDO $pdo, string $baseExpr, int $amount, string $unit): string
    {
        $u = strtoupper(trim($unit));
        if (!in_array($u, ['SECOND', 'MINUTE', 'HOUR', 'DAY'], true)) {
            $u = 'SECOND';
        }
        if (db_is_pgsql($pdo)) {
            return "({$baseExpr} - INTERVAL '{$amount} {$u}')";
        }
        return "DATE_SUB({$baseExpr}, INTERVAL {$amount} {$u})";
    }
}

if (!function_exists('db_cast_signed_int')) {
    function db_cast_signed_int(PDO $pdo, string $expr): string
    {
        return db_is_pgsql($pdo) ? "CAST({$expr} AS BIGINT)" : "CAST({$expr} AS SIGNED)";
    }
}

if (!function_exists('db_ilike')) {
    function db_ilike(PDO $pdo): string
    {
        return db_is_pgsql($pdo) ? 'ILIKE' : 'LIKE';
    }
}

if (!function_exists('db_last_insert_id')) {
    function db_last_insert_id(PDO $pdo, string $table, string $pkCol): int
    {
        if (db_is_pgsql($pdo)) {
            return (int) $pdo->lastInsertId("{$table}_{$pkCol}_seq");
        }
        return (int) $pdo->lastInsertId();
    }
}

if (!function_exists('db_is_unique_violation')) {
    function db_is_unique_violation(PDOException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode() ?? '');
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        return $driverCode === 1062 || $sqlState === '23505';
    }
}

if (!function_exists('is_https_request')) {
    function is_https_request(): bool
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        if (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443) {
            return true;
        }
        if (is_trusted_proxy()) {
            $forwardedProto = strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
            if ($forwardedProto === 'https' || str_starts_with($forwardedProto, 'https,')) {
                return true;
            }
            if (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on') {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('send_json')) {
    function send_json(array $payload, int $status = 200): void
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

if (!function_exists('fail')) {
    function fail(int $status, string $message): void
    {
        throw new ApiError($message, $status);
    }
}

if (!function_exists('require_method')) {
    function require_method(string $method): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
            if (!headers_sent()) {
                header('Allow: ' . $method);
            }
            fail(405, 'Method not allowed.');
        }
    }
}

if (!function_exists('read_json')) {
    function read_json(): array
    {
        $raw  = $GLOBALS['MOCK_INPUT_JSON'] ?? file_get_contents('php://input');
        $data = json_decode($raw === false || $raw === null ? '' : $raw, true);
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            fail(400, 'Invalid request.');
        }
        return $data;
    }
}

if (!function_exists('cf_str')) {
    /**
     * Returns string value strictly if scalar is a string; rejects arrays, objects, booleans, and numbers.
     */
    function cf_str(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}

if (!function_exists('cf_bool')) {
    /**
     * Strictly parses boolean inputs without silently treating arbitrary strings or arrays as true.
     */
    function cf_bool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            if ($value === 1) return true;
            if ($value === 0) return false;
            return null;
        }
        if (is_string($value)) {
            $v = strtolower(trim($value));
            if (in_array($v, ['1', 'true', 'yes', 'on'], true)) return true;
            if (in_array($v, ['0', 'false', 'no', 'off'], true)) return false;
        }
        return null;
    }
}

if (!function_exists('cf_str_len')) {
    function cf_str_len(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }
}

if (!function_exists('cf_valid_iso_date')) {
    function cf_valid_iso_date(mixed $value, int $minYear = 2000, int $maxYear = 2100): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $v = trim($value);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) {
            return null;
        }
        $y = (int) $m[1];
        $mo = (int) $m[2];
        $d = (int) $m[3];
        if ($y < $minYear || $y > $maxYear || !checkdate($mo, $d, $y)) {
            return null;
        }
        return $v;
    }
}

if (!function_exists('cf_valid_iso_month')) {
    function cf_valid_iso_month(mixed $value, int $minYear = 2000, int $maxYear = 2100): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $v = trim($value);
        if (!preg_match('/^(\d{4})-(\d{2})$/', $v, $m)) {
            return null;
        }
        $y = (int) $m[1];
        $mo = (int) $m[2];
        if ($y < $minYear || $y > $maxYear || $mo < 1 || $mo > 12) {
            return null;
        }
        return $v;
    }
}

if (!function_exists('cf_escape_like')) {
    function cf_escape_like(string $str): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $str);
    }
}

if (!function_exists('as_int')) {
    function as_int(mixed $value, int $min, int $max): ?int
    {
        if (is_int($value)) {
            $effMax = ($max > 2147483647 && db_is_pgsql()) ? 2147483647 : $max;
            return ($value >= $min && $value <= $effMax) ? $value : null;
        }
        if (!is_string($value)) {
            return null;
        }
        // Reject whitespace, '+' signs, floats, or scientific notation
        if (!preg_match('/^-?\d+$/', $value)) {
            return null;
        }
        $effMax = ($max > 2147483647 && db_is_pgsql()) ? 2147483647 : $max;
        $n = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $effMax]]);
        return $n === false ? null : $n;
    }
}

if (!function_exists('as_decimal')) {
    function as_decimal(mixed $value, float $min, float $max, int $maxDecimals = 2): ?string
    {
        if (is_string($value)) {
            if (!preg_match('/^-?\d+(?:\.\d{1,' . $maxDecimals . '})?$/', $value)) {
                return null;
            }
            $f = (float) $value;
        } elseif (is_int($value)) {
            $f = (float) $value;
        } elseif (is_float($value)) {
            if (!is_finite($value)) {
                return null;
            }
            $f = $value;
            if (abs(round($f, $maxDecimals) - $f) > 1e-6) {
                return null;
            }
        } else {
            return null;
        }

        if (!is_finite($f) || $f < $min || $f > $max) {
            return null;
        }
        return number_format($f, $maxDecimals, '.', '');
    }
}

set_exception_handler(function (Throwable $e): void {
    if ($e instanceof ApiError) {
        $status  = $e->getCode() ?: 400;
        $message = $e->getMessage();
    } else {
        error_log('[CafeFlow] ' . $e);
        if (PHP_SAPI === 'cli' && !isset($GLOBALS['MOCK_INPUT_JSON'])) {
            fwrite(STDERR, '[CafeFlow Error] ' . $e->getMessage() . PHP_EOL);
            exit(1);
        }
        $status  = 500;
        $message = 'Server error. Please try again.';
    }
    send_json(['success' => false, 'error' => $message], $status);
});
