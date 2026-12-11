<?php
/**
 * dbconnect2.php - database connection (2-file pattern: db_upass.php + this file).
 *
 * HOW TO SWITCH BETWEEN ENVIRONMENTS
 * ----------------------------------
 *  - Local development (XAMPP, WAMP, Docker...): nothing to do. The code connects
 *    over TCP/IP to 127.0.0.1:3306 using the credentials of db_upass.php.
 *  - users.iee.ihu.gr: upload the project and edit db_upass.php. The server is
 *    detected automatically (hostname / HTTP host) and the connection goes through
 *    the per-user Unix socket
 *        /home/student/{user}/mysql/run/mysql.sock   (students)
 *        /home/staff/{user}/mysql/run/mysql.sock     (staff)
 *  - To force one mode, set  $DB_FORCE = 'local'  or  'uni'  in db_upass.php.
 */
require_once __DIR__ . '/db_upass.php';

// Throw mysqli_sql_exception instead of printing warnings (the API turns them into JSON 500s).
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/** Returns the shared mysqli connection (created on first use). */
function db_connect(): mysqli
{
    global $DB_USER, $DB_PASS, $DB_NAME, $DB_UNI_ACCOUNT, $DB_FORCE;
    static $db = null;
    if ($db instanceof mysqli) {
        return $db;
    }

    $force = $DB_FORCE ?? '';
    $host  = $_SERVER['HTTP_HOST'] ?? '';
    $onUni = $force === 'uni'
        || ($force !== 'local' && (gethostname() === 'users.iee.ihu.gr' || stripos($host, 'iee.ihu.gr') !== false));

    if ($onUni) {
        // --- university server: Unix socket -----------------------------------
        $account = !empty($DB_UNI_ACCOUNT) ? $DB_UNI_ACCOUNT : get_current_user();
        $candidates = [
            "/home/student/iee/2022/{$account}/mysql/run/mysql.sock",
            "/home/staff/{$account}/mysql/run/mysql.sock",
        ];
        $socket = $candidates[0];
        foreach ($candidates as $c) {
            if (file_exists($c)) { $socket = $c; break; }
        }
        $db = new mysqli('localhost', $DB_USER, $DB_PASS, $DB_NAME, null, $socket);
    } else {
        // --- local machine: TCP/IP ---------------------------------------------
        $db = new mysqli('127.0.0.1', $DB_USER, $DB_PASS, $DB_NAME, 3306);
    }
    $db->set_charset('utf8mb4');
    return $db;
}

/** Prepares + executes a statement. $types uses bind_param letters (s, i, d). */
function db_run(string $sql, string $types = '', array $params = []): mysqli_stmt
{
    $st = db_connect()->prepare($sql);
    if ($types !== '') {
        $st->bind_param($types, ...$params);
    }
    $st->execute();
    return $st;
}

/** SELECT: returns all rows as associative arrays. */
function db_all(string $sql, string $types = '', array $params = []): array
{
    $st  = db_run($sql, $types, $params);
    $res = $st->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $st->close();
    return $rows;
}

/** SELECT: first row or null. */
function db_one(string $sql, string $types = '', array $params = []): ?array
{
    $rows = db_all($sql, $types, $params);
    return $rows[0] ?? null;
}

/** INSERT/UPDATE/DELETE: returns affected rows. */
function db_exec(string $sql, string $types = '', array $params = []): int
{
    $st = db_run($sql, $types, $params);
    $n  = $st->affected_rows;
    $st->close();
    return $n;
}
