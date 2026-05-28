<?php
declare(strict_types=1);

// Apply pending migrations from db/migrations/*.sql in lexicographic order.
// Runs each in its own transaction; refuses to continue past a failure.

require __DIR__ . '/../lib/db.php';

$pdo = db();

// The ledger table is created by 0001_init.sql, so on the very first run it
// won't exist yet — to_regclass returns NULL in that case.
$exists = (bool) $pdo->query(
    "SELECT to_regclass('schema_migrations') IS NOT NULL"
)->fetchColumn();

$applied = [];
if ($exists) {
    $applied = array_flip(
        $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN)
    );
}

$files = glob(__DIR__ . '/migrations/*.sql');
sort($files);

if (!$files) {
    fwrite(STDERR, "no migration files found in db/migrations/\n");
    exit(0);
}

foreach ($files as $file) {
    $version = basename($file, '.sql');
    if (isset($applied[$version])) {
        fwrite(STDERR, "skip  $version\n");
        continue;
    }
    fwrite(STDERR, "apply $version ... ");
    $sql = file_get_contents($file);
    if ($sql === false) {
        fwrite(STDERR, "FAIL: cannot read $file\n");
        exit(1);
    }
    $pdo->beginTransaction();
    try {
        $pdo->exec($sql);
        $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)')
            ->execute([$version]);
        $pdo->commit();
        fwrite(STDERR, "ok\n");
    } catch (Throwable $e) {
        $pdo->rollBack();
        fwrite(STDERR, "FAIL: " . $e->getMessage() . "\n");
        exit(1);
    }
}
fwrite(STDERR, "done\n");
