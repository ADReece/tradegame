<?php
/**
 * Applies every migration in this directory that has not been applied yet.
 *
 *   php migrations/migrate.php
 *
 * Migrations are PHP files named NNN_name.php. Each is included with the app
 * bootstrapped, so db_*() helpers and balance constants are available.
 */
if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
require dirname(__DIR__) . '/includes/bootstrap.php';

// ---------------------------------------------------------------------------
// Helpers available to migration files.
// ---------------------------------------------------------------------------
function column_exists(string $table, string $column): bool
{
    return (bool)db_val('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column]);
}

function add_column(string $table, string $column, string $definition): void
{
    if (!column_exists($table, $column)) {
        db()->query("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
    }
}

function modify_column(string $table, string $column, string $definition): void
{
    db()->query("ALTER TABLE `$table` MODIFY COLUMN `$column` $definition");
}

function index_exists(string $table, string $index): bool
{
    return (bool)db_val('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$table, $index]);
}


db_exec('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(120) NOT NULL PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
$applied = array_column(db_all('SELECT name FROM migrations'), 'name');

$files = glob(__DIR__ . '/[0-9]*_*.php');
sort($files);
// Each migration runs in its own scope so its top-level variables (e.g. a
// `foreach (... as [$name, ...])`) cannot overwrite the runner's.
$runMigration = static function (string $__file): void {
    require $__file;
};

$ran = 0;
foreach ($files as $file) {
    $name = basename($file, '.php');
    if (in_array($name, $applied, true)) continue;
    echo "Applying $name ... ";
    $start = microtime(true);
    $runMigration($file);
    db_exec('INSERT INTO migrations (name) VALUES (?)', [$name]);
    printf("done (%.1fs)\n", microtime(true) - $start);
    $ran++;
}
echo $ran ? "$ran migration(s) applied.\n" : "Nothing to apply.\n";

