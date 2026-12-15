<?php
/**
 * Create a separate DEVELOPMENT database and apply the Flowborn migrations to it.
 * Command line only. Run from the project root:
 *
 *   C:\xampp\php\php.exe database\setup_dev_db.php            (creates `flowborn_dev`)
 *   C:\xampp\php\php.exe database\setup_dev_db.php --db=x_dev
 *
 * Safety:
 *  - The target name must end in "_dev" and may never be the app database (`nicoledb`).
 *  - The target must NOT exist yet. This script never drops, truncates or deletes anything.
 *  - It never connects to the app database or any other database: only to the server
 *    (to create the new database) and to the new database itself. No real records or
 *    password hashes are copied; the pre-migration tables come from
 *    database/dev/000_legacy_baseline.sql (structure only).
 *  - Migrations are validated and run exactly as run_migrations.php runs them
 *    (mysql client, --binary-mode, target guard), then run a second time to prove
 *    they are re-runnable.
 *  - Test accounts get random passwords, printed on this terminal only.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/runner_helpers.php';

// Same server credentials as db.php (localhost / root / no password). The database
// name from db.php is deliberately NOT used: this script must never open it.
const DEV_HOST = 'localhost';
const DEV_USER = 'root';
const DEV_PASS = '';
const PROTECTED_DATABASES = ['nicoledb', 'mysql', 'information_schema', 'performance_schema', 'sys', 'phpmyadmin', 'test'];
const MARKER_TABLE = '_fb_dev_marker';
const MIGRATION_FILES = ['001_account_roles_permissions.sql', '002_shop_core.sql'];
const SYSTEM_ACCOUNTS = ['super' => 'fbsuperadmin@gmail.com', 'admin' => 'fbadmin@gmail.com', 'staff' => 'fbstaff@gmail.com'];
const LEGACY_TEST_ACCOUNTS = [
    ['Legacy', 'Tester One', 'legacy.one@example.test', '09170000001'],
    ['Legacy', 'Tester Two', 'legacy.two@example.test', '09170000002'],
];

$MYSQL_BIN = rtrim(getenv('MYSQL_BIN') ?: 'C:/xampp/mysql/bin', '/\\');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function say(string $s = ''): void { fwrite(STDOUT, $s . PHP_EOL); }
function stop(string $s): never { fwrite(STDERR, PHP_EOL . 'STOPPED: ' . $s . PHP_EOL); exit(1); }

function server(?string $db = null): mysqli
{
    $c = new mysqli(DEV_HOST, DEV_USER, DEV_PASS, $db ?? '');
    $c->set_charset('utf8mb4');
    return $c;
}

function run_sql_file(string $db, string $sql, string $label): string
{
    global $MYSQL_BIN;
    $cmd = [$MYSQL_BIN . '/mysql.exe', '--host=' . DEV_HOST, '--user=' . DEV_USER, '--default-character-set=utf8mb4',
            '--binary-mode', '--table', '--show-warnings', $db];
    [$code, $out, $err] = run_process($cmd, target_guard_sql($db) . $sql);
    if ($code !== 0) {
        stop("$label failed on `$db`:\n" . trim($err));
    }
    return trim($out);
}

function hash_line(string $var, string $plain): string
{
    $hash = password_hash($plain, PASSWORD_DEFAULT);
    if (!preg_match('~^\$2y\$\d\d\$[./A-Za-z0-9]{53}$~', $hash)) stop('Unexpected hash format.');
    return "SET @$var = '$hash';\n";
}

/** Row counts and a structure fingerprint, to show a second run changes nothing. */
function fingerprint(string $db): array
{
    $c = server($db);
    $out = [];
    foreach ($c->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME")->fetch_all() as [$t]) {
        $out['rows:' . $t] = (int) $c->query('SELECT COUNT(*) FROM `' . str_replace('`', '``', $t) . '`')->fetch_row()[0];
    }
    $cols = $c->query("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
                       WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION")->fetch_all();
    $keys = $c->query("SELECT TABLE_NAME, CONSTRAINT_NAME, CONSTRAINT_TYPE FROM information_schema.TABLE_CONSTRAINTS
                       WHERE CONSTRAINT_SCHEMA = DATABASE() ORDER BY 1, 2")->fetch_all();
    $out['structure'] = hash('sha256', json_encode([$cols, $keys]));
    $out['account_hashes'] = hash('sha256', json_encode($c->query('SELECT id, email, password FROM user_info ORDER BY id')->fetch_all()));
    $c->close();
    return $out;
}

/* ---------- 1. Target name checks ---------- */
$db = 'flowborn_dev';
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--db=(.+)$/', $arg, $m)) $db = $m[1];
    else stop("Unknown argument $arg. Usage: php database/setup_dev_db.php [--db=name_dev]");
}
if (!preg_match('/^[a-z0-9_]{1,50}_dev$/', $db) || in_array(strtolower($db), PROTECTED_DATABASES, true)) {
    stop("`$db` is not an allowed development database name (lowercase, ending in _dev, not a protected database).");
}

$root = server();
$stmt = $root->prepare('SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
$stmt->bind_param('s', $db);
$stmt->execute();
if ($stmt->get_result()->fetch_row()) {
    stop("`$db` already exists. This script never reuses or drops a database. Remove it yourself in phpMyAdmin if you want a fresh one.");
}
$schemas = array_column($root->query('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA')->fetch_all(), 0);
$schemas[] = $db;

/* ---------- 2. Validate every file before creating anything ---------- */
$baseline = file_get_contents(__DIR__ . '/dev/000_legacy_baseline.sql');
if (!$baseline || $problems = database_level_problems($baseline)) {
    stop('Baseline file missing or rejected: ' . implode('; ', $problems ?? []));
}
$migrations = [];
foreach (MIGRATION_FILES as $f) {
    $sql = file_get_contents(__DIR__ . '/migrations/' . $f);
    if (!$sql) stop("Migration $f is missing.");
    if ($problems = validate_migration_sql($sql, $schemas)) stop("Migration $f rejected:\n  - " . implode("\n  - ", $problems));
    $migrations[$f] = $sql;
}
say("1/6 Target `$db` is new and allowed; baseline and " . count($migrations) . ' migrations passed validation.');

/* ---------- 3. Create the database and its marker ---------- */
$root->query('CREATE DATABASE `' . $db . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
$root->close();
$c = server($db);
$c->query('CREATE TABLE `' . MARKER_TABLE . '` (purpose VARCHAR(100) NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
$c->query("INSERT INTO `" . MARKER_TABLE . "` (purpose) VALUES ('Flowborn development database. Test data only.')");
$c->close();
say("2/6 Created `$db` with marker table " . MARKER_TABLE . '.');

/* ---------- 4. Legacy baseline + two fictional pre-migration accounts ---------- */
run_sql_file($db, $baseline, 'Baseline');
$passwords = [];
$c = server($db);
foreach (LEGACY_TEST_ACCOUNTS as [$first, $last, $email, $phone]) {
    $plain = temp_password();
    $hash = password_hash($plain, PASSWORD_DEFAULT);
    $stmt = $c->prepare('INSERT INTO user_info (firstname, lastname, email, phone, password) VALUES (?, ?, ?, ?, ?)');
    $stmt->bind_param('sssss', $first, $last, $email, $phone, $hash);
    $stmt->execute();
    $passwords[$email] = ['Legacy (no role)', $plain];
}
$c->close();
say('3/6 Loaded the legacy table structure and 2 fictional legacy accounts (role NULL, like the live ones).');

/* ---------- 5. Migrations, first run ---------- */
$set = '';
foreach (SYSTEM_ACCOUNTS as $key => $email) {
    $plain = temp_password();
    $set .= hash_line('hash_' . $key, $plain);
    $passwords[$email] = [ucfirst($key === 'super' ? 'Super Admin' : $key), $plain];
}
foreach ($migrations as $f => $sql) {
    $out = run_sql_file($db, (str_starts_with($f, '001_') ? $set : '') . $sql, "Migration $f");
    say("4/6 $f applied. Verification output:");
    say(preg_replace('/^/m', '      ', $out));
}

/* ---------- 6. Second run must change nothing ---------- */
$before = fingerprint($db);
$set2 = '';
foreach (SYSTEM_ACCOUNTS as $key => $_) $set2 .= hash_line('hash_' . $key, temp_password());
foreach ($migrations as $f => $sql) {
    run_sql_file($db, (str_starts_with($f, '001_') ? $set2 : '') . $sql, "Second run of $f");
}
$after = fingerprint($db);
$diff = array_keys(array_diff_assoc($after, $before) + array_diff_assoc($before, $after));
if ($diff) {
    stop('The second run changed: ' . implode(', ', $diff));
}
say('5/6 Second run of both migrations: no change in row counts, structure or password hashes.');

say('6/6 Done. Test accounts (development only; printed here, stored nowhere in plaintext):');
foreach ($passwords as $email => [$role, $plain]) {
    say(sprintf('      %-18s %-28s %s', $role, $email, $plain));
}
say("Point a local web server at it with the environment variable FLOWBORN_DB=$db.");
