<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function db(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $dsn = sprintf(
        'pgsql:host=%s;port=%s;dbname=%s',
        config_require('PGHOST'),
        config('PGPORT', '5432'),
        config_require('PGDATABASE'),
    );
    $pdo = new PDO($dsn, config_require('PGUSER'), config_require('PGPASSWORD'), [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    return $pdo;
}

// pdo_pgsql returns BYTEA columns as PHP stream resources, not strings —
// (string) casting one gives "Resource id #N" and silently corrupts the
// bytes. Funnel all BYTEA reads through here before handing to bridge_decrypt.
function bridge_bytea_bytes(mixed $value): string {
    if (is_resource($value)) {
        $s = stream_get_contents($value);
        if ($s === false) throw new RuntimeException('failed to read BYTEA stream');
        return $s;
    }
    if (is_string($value)) return $value;
    throw new RuntimeException('expected BYTEA value, got ' . get_debug_type($value));
}
