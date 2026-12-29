<?php
declare(strict_types=1);

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];

$connectionUrl = getenv('DATABASE_URL_POOLED')
    ?: getenv('DATABASE_URL')
    ?: getenv('POSTGRES_URL')
    ?: getenv('POSTGRES_URL_NON_POOLING')
    ?: getenv('MYSQL_URL')
    ?: '';

$customHost = getenv('CLINIC_DB_HOST') ?: '';

if ($connectionUrl === '' && $customHost === '' && getenv('VERCEL')) {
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
        $port = $parts['port'] ?? 5432;
        $isLocal = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        $sslmode = $queryParams['sslmode'] ?? ($isLocal ? 'prefer' : 'require');
        $dsn = "pgsql:host={$host};port={$port};dbname={$dbname};sslmode={$sslmode}";
        return new PDO($dsn, $username, $password, $options);
    }

    if ($scheme === 'mysql' || $scheme === 'mysql2') {
        $port = $parts['port'] ?? 3306;
        $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";
        $sslMode = strtolower((string)($queryParams['ssl-mode'] ?? $queryParams['sslmode'] ?? ''));
        if ($sslMode === 'required' || $sslMode === 'require' || $sslMode === 'verify_ca' || $sslMode === 'verify_identity') {
            $caPath = getenv('CLINIC_DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt';
            if (is_file($caPath) && defined('PDO::MYSQL_ATTR_SSL_CA')) {
                $options[PDO::MYSQL_ATTR_SSL_CA] = $caPath;
            }
        }
        return new PDO($dsn, $username, $password, $options);
    }

    throw new RuntimeException("Unsupported database scheme: {$scheme}");
}

// Default: local XAMPP MySQL or explicit CLINIC_DB_* env vars
$host = $customHost !== '' ? $customHost : '127.0.0.1';
$port = getenv('CLINIC_DB_PORT') ?: '3306';
$database = getenv('CLINIC_DB_NAME') ?: 'clinic';
$username = getenv('CLINIC_DB_USER') ?: 'root';
$password = getenv('CLINIC_DB_PASSWORD') ?: '';
$dsn = "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";

$useSsl = in_array(strtolower((string)(getenv('CLINIC_DB_SSL') ?: '')), ['1', 'true', 'required', 'require'], true);
if ($useSsl && defined('PDO::MYSQL_ATTR_SSL_CA')) {
    $caPath = getenv('CLINIC_DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt';
    if (is_file($caPath)) {
        $options[PDO::MYSQL_ATTR_SSL_CA] = $caPath;
    }
}

return new PDO($dsn, $username, $password, $options);
