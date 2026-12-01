<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Pdo\Mysql;

// Run as the host administrator; credentials stay in the private migration directory.
// Usage: php ops/database/mysql-migration.php prepare|copy|verify PRIVATE_DIR DATABASE [SQLITE]
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[$script, $action, $private, $database] = $argv;
if (! in_array($database, ['csi_migration_stage', 'csi_intelligence'], true)) {
    throw new RuntimeException('Unexpected target database');
}
$settings = json_decode(file_get_contents($private.'/mysql.json'), true, flags: JSON_THROW_ON_ERROR);
$settings['database'] = $database;
if ($action === 'copy' && $database === 'csi_intelligence' && ! is_file(__DIR__.'/../../storage/framework/down')) {
    throw new RuntimeException('Final import requires application maintenance mode');
}
config(['database.default' => 'migration_mysql', 'database.connections.migration_mysql' => array_merge(
    config('database.connections.mysql'), $settings, ['driver' => 'mysql', 'url' => null, 'unix_socket' => '', 'strict' => true]
)]);
$db = DB::connection();
if ($action === 'prepare') {
    if ($db->select('SHOW TABLES')) {
        throw new RuntimeException('Schema preparation requires an empty target database');
    }
    $code = Artisan::call('migrate', ['--force' => true]);
    echo Artisan::output();
    exit($code);
}
$source = new PDO('sqlite:'.($argv[4] ?? __DIR__.'/../../database/database.sqlite'), options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$target = $db->getPdo();
$target->exec("SET SESSION time_zone = '+00:00'");
$tables = $source->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$targetTables = $target->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
sort($targetTables);
if ($tables !== $targetTables) {
    throw new RuntimeException('Source/target table names differ');
}
$report = [];
function normalizeValue(mixed $value, string $type): mixed
{
    if ($value === null) {
        return null;
    }
    if ($type === 'json') {
        $sort = function ($v) use (&$sort) {
            if (is_object($v)) {
                $items = get_object_vars($v);
                ksort($items);
                foreach ($items as &$item) {
                    $item = $sort($item);
                }

                return (object) $items;
            }

            return is_array($v) ? array_map($sort, $v) : $v;
        };

        return $sort(json_decode((string) $value, flags: JSON_THROW_ON_ERROR));
    }
    if (in_array($type, ['float', 'double', 'decimal'], true)) {
        return (string) (float) $value;
    }

    return (string) $value;
}
try {
    if ($action === 'copy') {
        $target->exec('SET FOREIGN_KEY_CHECKS=0');
        $target->beginTransaction();
        foreach ($tables as $table) {
            $target->exec("DELETE FROM `$table`");
        }
    } elseif ($action !== 'verify') {
        throw new RuntimeException('Unexpected action');
    }
    foreach ($tables as $table) {
        $columns = $target->query("SHOW FULL COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
        $types = [];
        $primary = [];
        foreach ($columns as $column) {
            if (! preg_match('/(?:VIRTUAL|STORED) GENERATED/', $column['Extra'])) {
                $types[$column['Field']] = preg_replace('/\(.*/', '', $column['Type']);
            }
            if ($column['Key'] === 'PRI') {
                $primary[] = '`'.$column['Field'].'`';
            }
        }
        $names = array_keys($types);
        $sourceColumns = $source->query("PRAGMA table_info(`$table`)")->fetchAll(PDO::FETCH_ASSOC);
        $sourceNames = array_column($sourceColumns, 'name');
        $sortedNames = $names;
        sort($sortedNames);
        sort($sourceNames);
        if ($sortedNames !== $sourceNames) {
            throw new RuntimeException("Source/target columns differ for $table");
        }
        $quoted = '`'.implode('`,`', $names).'`';
        // All project tables have stable primary keys except admin pivot tables.
        $order = implode(',', $primary ?: array_map(fn ($n) => '`'.$n.'`', $names));
        $rows = $source->query("SELECT $quoted FROM `$table` ORDER BY $order");
        $sourceHash = hash_init('sha256');
        $count = 0;
        $batch = [];
        $batchBytes = 0;
        $insert = function () use (&$batch, &$batchBytes, $target, $table, $quoted, $names): void {
            if (! $batch) {
                return;
            }
            $sql = "INSERT INTO `$table` ($quoted) VALUES ".implode(',', array_fill(0, count($batch), '('.implode(',', array_fill(0, count($names), '?')).')'));
            $target->prepare($sql)->execute(array_merge(...$batch));
            $batch = [];
            $batchBytes = 0;
        };
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            $normal = [];
            foreach ($types as $name => $type) {
                $normal[$name] = normalizeValue($row[$name], $type);
            }
            hash_update($sourceHash, json_encode($normal, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
            if ($action === 'copy') {
                $batch[] = array_values($row);
                $batchBytes += strlen(serialize($row));
                if (count($batch) >= 100 || $batchBytes >= 2_000_000) {
                    $insert();
                }
            }
            $count++;
        }
        if ($action === 'copy') {
            $insert();
        }
        $targetHash = hash_init('sha256');
        $target->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, false);
        $actual = $target->query("SELECT $quoted FROM `$table` ORDER BY $order");
        $actualCount = 0;
        while ($row = $actual->fetch(PDO::FETCH_ASSOC)) {
            $normal = [];
            foreach ($types as $name => $type) {
                $normal[$name] = normalizeValue($row[$name], $type);
            }
            hash_update($targetHash, json_encode($normal, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
            $actualCount++;
        }
        $actual->closeCursor();
        $target->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, true);
        $expectedHash = hash_final($sourceHash);
        if ($actualCount !== $count || hash_final($targetHash) !== $expectedHash) {
            $left = $source->query("SELECT $quoted FROM `$table` ORDER BY $order");
            $right = $target->query("SELECT $quoted FROM `$table` ORDER BY $order");
            while ($a = $left->fetch(PDO::FETCH_ASSOC)) {
                $b = $right->fetch(PDO::FETCH_ASSOC);
                foreach ($types as $name => $type) {
                    if (json_encode(normalizeValue($a[$name], $type)) !== json_encode(normalizeValue($b[$name], $type))) {
                        file_put_contents($private.'/mismatch.json', json_encode(['table' => $table, 'column' => $name, 'type' => $type, 'source' => $a[$name], 'target' => $b[$name]], JSON_PRETTY_PRINT));
                        throw new RuntimeException("Data verification failed for $table.$name ($type)");
                    }
                }
            }
            throw new RuntimeException("Data verification failed for $table ($count/$actualCount)");
        }
        $report[$table] = ['rows' => $count, 'sha256' => $expectedHash];
        echo "$table: $count verified\n";
    }
    // Re-enabling MySQL foreign keys does not validate already imported rows.
    $keys = $target->query('SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = '.$target->quote($database).' AND REFERENCED_TABLE_NAME IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($keys as $key) {
        ['TABLE_NAME' => $table, 'COLUMN_NAME' => $column, 'REFERENCED_TABLE_NAME' => $parent, 'REFERENCED_COLUMN_NAME' => $ref] = $key;
        $missing = $target->query("SELECT COUNT(*) FROM `$table` c LEFT JOIN `$parent` p ON c.`$column`=p.`$ref` WHERE c.`$column` IS NOT NULL AND p.`$ref` IS NULL")->fetchColumn();
        if ($missing) {
            throw new RuntimeException("Foreign key violation: $table.$column");
        }
    }
    if ($action === 'copy') {
        $target->commit();
        $target->exec('SET FOREIGN_KEY_CHECKS=1');
        // Deleted IDs remain reserved after moving from SQLite to MySQL.
        foreach ($source->query('SELECT name, seq FROM sqlite_sequence')->fetchAll(PDO::FETCH_ASSOC) as $sequence) {
            $table = $sequence['name'];
            if (in_array($table, $tables, true)) {
                $next = (int) $sequence['seq'] + 1;
                $target->exec("ALTER TABLE `$table` AUTO_INCREMENT = $next");
            }
        }
    }
    file_put_contents($private.'/'.$database.'-'.$action.'-verified.json', json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    echo count($report).' tables verified; '.array_sum(array_column($report, 'rows'))." rows; all foreign keys valid\n";
} catch (Throwable $e) {
    if ($target->inTransaction()) {
        $target->rollBack();
    }
    // PDO/Laravel exception messages can include customer records or credentials.
    fwrite(STDERR, 'Migration failed: '.get_class($e).'; code '.$e->getCode().'; table '.($table ?? 'schema').". Inspect private error report.\n");
    file_put_contents($private.'/error.txt', (string) $e);
    exit(1);
}
