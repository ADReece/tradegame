<?php
/**
 * Thin mysqli wrapper. Every query goes through a prepared statement.
 *
 *   db_all('SELECT * FROM items WHERE rarity = ?', [3])   -> array of rows
 *   db_row('SELECT * FROM players WHERE pid = ?', [$pid]) -> row or null
 *   db_val('SELECT COUNT(*) FROM players')                -> scalar
 *   db_exec('UPDATE players SET silver = silver + ? WHERE pid = ?', [10, $pid]) -> affected rows
 */

function db(): mysqli
{
    return $GLOBALS['db'];
}

function db_connect(array $cfg): mysqli
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $link = new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name'], (int)($cfg['port'] ?? 3306));
    $link->set_charset('utf8mb4');
    // PHP runs in UTC (bootstrap.php); make NOW()/FROM_UNIXTIME agree with it
    // whatever the server's system time zone is.
    $link->query("SET time_zone = '+00:00'");
    $GLOBALS['db'] = $link;
    return $link;
}

function db_stmt(string $sql, array $params = []): mysqli_stmt
{
    $stmt = db()->prepare($sql);
    if ($params) {
        $types = '';
        foreach ($params as $p) {
            $types .= is_int($p) ? 'i' : (is_float($p) ? 'd' : 's');
        }
        $stmt->bind_param($types, ...array_values($params));
    }
    $stmt->execute();
    return $stmt;
}

function db_all(string $sql, array $params = []): array
{
    $stmt = db_stmt($sql, $params);
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function db_row(string $sql, array $params = []): ?array
{
    $stmt = db_stmt($sql, $params);
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function db_val(string $sql, array $params = [])
{
    $row = db_row($sql, $params);
    return $row ? array_values($row)[0] : null;
}

function db_exec(string $sql, array $params = []): int
{
    $stmt = db_stmt($sql, $params);
    $n = $stmt->affected_rows;
    $stmt->close();
    return $n;
}

function db_insert_id(): int
{
    return (int)db()->insert_id;
}

function db_transaction(callable $fn)
{
    db()->begin_transaction();
    try {
        $result = $fn();
        db()->commit();
        return $result;
    } catch (Throwable $e) {
        db()->rollback();
        throw $e;
    }
}
