<?php
declare(strict_types=1);

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];

$readEnv = static function (string $key): string {
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return (string)$val;
    }
    if (!empty($_ENV[$key])) {
        return (string)$_ENV[$key];
    }
    if (!empty($_SERVER[$key])) {
        return (string)$_SERVER[$key];
    }
    return '';
};

$firstEnv = static function (array $keys) use ($readEnv): string {
    foreach ($keys as $key) {
        $val = $readEnv($key);
        if ($val !== '') {
            return $val;
        }
    }
    return '';
};

$connectionUrl = $firstEnv([
    'DATABASE_URL_POOLED',
    'DATABASE_URL',
    'POSTGRES_URL',
    'POSTGRES_PRISMA_URL',
    'POSTGRES_URL_NON_POOLING',
    'DATABASE_URL_UNPOOLED',
    'NEON_DATABASE_URL',
    'SUPABASE_DB_URL',
    'MYSQL_URL',
    'MYSQL_PUBLIC_URL',
]);

$pgHost = $firstEnv(['POSTGRES_HOST', 'PGHOST']);
$customHost = $readEnv('CLINIC_DB_HOST');
$isVercel = $readEnv('VERCEL') !== '';

if ($connectionUrl === '' && $pgHost === '' && $customHost === '' && $isVercel) {
    throw new RuntimeException(
        'Database is not configured on Vercel. Add a Postgres database (Neon/Supabase) in Vercel Storage or set CLINIC_DB_HOST, CLINIC_DB_NAME, CLINIC_DB_USER, and CLINIC_DB_PASSWORD.'
    );
}

if ($connectionUrl !== '') {
    $parts = parse_url($connectionUrl);
    if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
        throw new RuntimeException('Invalid DATABASE_URL format.');
    }

    $scheme = strtolower($parts['scheme']);
    $host = $parts['host'];
    $dbname = ltrim($parts['path'] ?? '', '/');
    $username = isset($parts['user']) ? rawurldecode($parts['user']) : '';
    $password = isset($parts['pass']) ? rawurldecode($parts['pass']) : '';
    parse_str($parts['query'] ?? '', $queryParams);

    if ($scheme === 'postgres' || $scheme === 'postgresql') {
        $port = (int)($parts['port'] ?? 5432);
        $isLocal = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        $sslmode = $queryParams['sslmode'] ?? ($isLocal ? 'prefer' : 'require');
        $isPooler = $port === 6543
            || !empty($queryParams['pgbouncer'])
            || str_contains(strtolower($host), 'pooler.supabase.com');
        if ($isPooler) {
            // PgBouncer / Supavisor transaction mode does not support server-side prepared statements
            $options[PDO::ATTR_EMULATE_PREPARES] = true;
        }
        $dsn = "pgsql:host={$host};port={$port};dbname={$dbname};sslmode={$sslmode}";
        return new PDO($dsn, $username, $password, $options);
    }

    if ($scheme === 'mysql' || $scheme === 'mysql2') {
        $port = $parts['port'] ?? 3306;
        $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";
        $sslMode = strtolower((string)($queryParams['ssl-mode'] ?? $queryParams['sslmode'] ?? ''));
        if ($sslMode === 'required' || $sslMode === 'require' || $sslMode === 'verify_ca' || $sslMode === 'verify_identity') {
            $caPath = $readEnv('CLINIC_DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt';
            if (is_file($caPath) && defined('PDO::MYSQL_ATTR_SSL_CA')) {
                $options[PDO::MYSQL_ATTR_SSL_CA] = $caPath;
            }
        }
        return new PDO($dsn, $username, $password, $options);
    }

    throw new RuntimeException("Unsupported database scheme: {$scheme}");
}

if ($pgHost !== '') {
    $port = (int)($firstEnv(['POSTGRES_PORT', 'PGPORT']) ?: '5432');
    $database = $firstEnv(['POSTGRES_DATABASE', 'PGDATABASE']) ?: 'postgres';
    $username = $firstEnv(['POSTGRES_USER', 'PGUSER']) ?: 'postgres';
    $password = $firstEnv(['POSTGRES_PASSWORD', 'PGPASSWORD']);
    $isLocal = in_array($pgHost, ['127.0.0.1', 'localhost', '::1'], true);
    $sslmode = $isLocal ? 'prefer' : 'require';
    if ($port === 6543 || str_contains(strtolower($pgHost), 'pooler.supabase.com')) {
        $options[PDO::ATTR_EMULATE_PREPARES] = true;
    }
    $dsn = "pgsql:host={$pgHost};port={$port};dbname={$database};sslmode={$sslmode}";
    return new PDO($dsn, $username, $password, $options);
}

// Default: local XAMPP MySQL or explicit CLINIC_DB_* env vars
$host = $customHost !== '' ? $customHost : '127.0.0.1';
$port = $readEnv('CLINIC_DB_PORT') ?: '3306';
$database = $readEnv('CLINIC_DB_NAME') ?: 'clinic';
$username = $readEnv('CLINIC_DB_USER') ?: 'root';
$password = $readEnv('CLINIC_DB_PASSWORD');
$dsn = "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";

$useSsl = in_array(strtolower($readEnv('CLINIC_DB_SSL')), ['1', 'true', 'required', 'require'], true);
if ($useSsl && defined('PDO::MYSQL_ATTR_SSL_CA')) {
    $caPath = $readEnv('CLINIC_DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt';
    if (is_file($caPath)) {
        $options[PDO::MYSQL_ATTR_SSL_CA] = $caPath;
    }
}

return new PDO($dsn, $username, $password, $options);
