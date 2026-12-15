<?php
/**
 * Runner for the Flowborn migrations, applied in order:
 *   001_account_roles_permissions.sql  roles, permissions, three system accounts
 *   002_shop_core.sql                  settings, catalogue, inventory, customers, orders, payments
 * Command line only. Run from the project root:
 *
 *   Trial on a throwaway copy (prints no passwords; the copy is dropped afterwards):
 *     C:\xampp\php\php.exe database\run_migrations.php --trial
 *
 *   Real run on the app database (backs up first, asks for confirmation,
 *   shows the temporary passwords on THIS terminal only):
 *     C:\xampp\php\php.exe database\run_migrations.php --apply
 *
 * Plaintext temporary passwords exist only in this process's memory and on your
 * screen. They are never written to the database, a file, a log or Git. Only
 * password_hash() output is stored.
 */

if (PHP_SAPI !== 'cli') {               // never runnable from a browser
    http_response_code(404);
    exit;
}

require __DIR__ . '/runner_helpers.php';

const EXPECTED_APP_DB = 'nicoledb';
const TRIAL_DB        = 'nicoledb_migration_test';
const MARKER_TABLE    = '_fb_trial_marker';     // proves the trial copy was created by this run
const MIGRATIONS_DIR  = __DIR__ . '/migrations';
const MIGRATION_FILES = ['001_account_roles_permissions.sql', '002_shop_core.sql'];
const BACKUP_DIR      = __DIR__ . '/backups';
const ACCOUNTS        = [
    'super' => ['email' => 'fbsuperadmin@gmail.com', 'role' => 'Super Admin'],
    'admin' => ['email' => 'fbadmin@gmail.com',      'role' => 'Admin'],
    'staff' => ['email' => 'fbstaff@gmail.com',      'role' => 'Staff'],
];

/** What db_snapshot() compares, and what it does not. Printed at the start of a trial. */
const SNAPSHOT_COVERS = [
    'every row and column of every base table (SHA-256 of the values, in primary-key order)',
    'database default character set and collation',
    'tables: type, engine, row format, collation, options, comment',
    'columns: name, position, type, nullability, default, extra, charset, collation, comment, generated expression',
    'indexes: name, columns, order, uniqueness, prefix length, type',
    'constraints: primary key, unique, foreign key, check (names and types)',
    'foreign keys: columns, referenced table and column, ON UPDATE / ON DELETE rules',
    'check constraint expressions',
    'views, triggers, stored procedures/functions with parameters, and events (definitions)',
];
const SNAPSHOT_DOES_NOT_COVER = [
    'AUTO_INCREMENT counters (an INSERT that finds an existing row may still reserve an id)',
    'table statistics and storage sizes',
    'server-level state: user accounts and privileges, global variables, other databases',
    'contents of SEQUENCE objects (nicoledb has none; their definitions are listed under tables)',
];

$MODE = ($argc === 2) ? $argv[1] : '';
if (!in_array($MODE, ['--trial', '--apply'], true)) {
    fwrite(STDERR, "Usage: php database/run_migrations.php --trial | --apply\n");
    exit(2);
}

// Any unexpected error stops the script through fail(), so shutdown cleanup still runs.
set_exception_handler(function (Throwable $e) {
    fail('Unexpected error: ' . $e->getMessage());
});

// Reuse the app's connection settings from db.php (credentials stay in one place).
// db.php prints an alert script when it connects; discard that output.
ob_start();
require dirname(__DIR__) . '/db.php';
ob_end_clean();
$conn->close();

// The source database must be exactly `nicoledb`, and the trial copy a different database.
if ($dbname !== EXPECTED_APP_DB || TRIAL_DB === EXPECTED_APP_DB) {
    fail("db.php points to `$dbname`, expected `" . EXPECTED_APP_DB . '`. Nothing was changed.');
}
$APP_DB = EXPECTED_APP_DB;

$MYSQL_BIN = rtrim(getenv('MYSQL_BIN') ?: 'C:/xampp/mysql/bin', '/\\');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);


/* ===========================================================================
 * Helpers that use the database
 * ========================================================================= */

function say(string $line = ''): void
{
    fwrite(STDOUT, $line . PHP_EOL);
}

function fail(string $message, int $code = 1): never
{
    fwrite(STDERR, PHP_EOL . 'STOPPED: ' . $message . PHP_EOL);
    exit($code);   // shutdown functions (trial cleanup) still run
}

function client_args(): array
{
    global $host, $user, $pass;
    $args = ['--host=' . $host, '--user=' . $user, '--default-character-set=utf8mb4'];
    if ($pass !== '') {
        $args[] = '--password=' . $pass;
    }
    return $args;
}

/**
 * mysql client invocation bound to one database.
 * --binary-mode: the client does not interpret its own commands (\u, \r, \!, system,
 * connect, source, ...) in piped input, so input cannot switch database or run programs.
 */
function mysql_cmd(string $database, array $extra = []): array
{
    global $MYSQL_BIN;
    return array_merge([$MYSQL_BIN . '/mysql.exe'], client_args(), ['--binary-mode'], $extra, [$database]);
}

/** Connection to one database ('' = server only). */
function db(string $name): mysqli
{
    global $host, $user, $pass;
    $c = new mysqli($host, $user, $pass, $name);
    $c->set_charset('utf8mb4');
    return $c;
}

function quote_ident(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

function all_schemas(): array
{
    $c = db('');
    $names = array_column($c->query('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA')->fetch_all(), 0);
    $c->close();
    return $names;
}

function database_exists(string $name): bool
{
    $c = db('');
    $stmt = $c->prepare('SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $exists = (bool) $stmt->get_result()->fetch_row();
    $c->close();
    return $exists;
}

/** mysqldump of exactly one database into a new file in database/backups/. Read-only on the source. */
function backup(string $database): string
{
    global $MYSQL_BIN;
    if (!is_dir(BACKUP_DIR) && !mkdir(BACKUP_DIR, 0700, true)) {
        fail('Could not create ' . BACKUP_DIR . '. Nothing was changed.');
    }
    // Unique name; an existing backup file is never overwritten.
    $file = BACKUP_DIR . '/' . $database . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '-before-migrations.sql';
    if (file_exists($file)) {
        fail("Backup file $file already exists. Nothing was changed.");
    }
    [$code, , $err] = run_process(
        array_merge(
            [$MYSQL_BIN . '/mysqldump.exe'],
            client_args(),
            // One database name and no --databases/--all-databases: the dump contains no
            // CREATE DATABASE or USE, so it can only load into the database the importer selects.
            ['--single-transaction', '--routines', '--triggers', '--events', '--hex-blob', $database]
        ),
        null,
        $file
    );
    if ($code !== 0 || !is_file($file) || filesize($file) === 0) {
        fail("Backup of `$database` failed. Nothing was changed.\n" . trim($err));
    }
    $problems = validate_dump_sql(file_get_contents($file));
    if ($problems) {
        fail('The backup contains ' . implode('; ', $problems) . '. Refusing to continue. Nothing was changed.');
    }
    return $file;
}

/**
 * SHA-256 of every row and column of one table, read in primary-key order (or by all
 * columns if there is no primary key). NULL and '' hash differently. Any read error
 * throws, so a table that cannot be read can never count as "unchanged".
 */
function table_content(mysqli $c, string $table): string
{
    $stmt = $c->prepare(
        'SELECT COLUMN_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION'
    );
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $columns = array_column($stmt->get_result()->fetch_all(), 0);

    $stmt = $c->prepare(
        "SELECT COLUMN_NAME FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX"
    );
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $order = array_column($stmt->get_result()->fetch_all(), 0) ?: $columns;

    if (!$columns) {
        throw new RuntimeException("Could not read the columns of table $table.");
    }

    $sql = 'SELECT ' . implode(', ', array_map('quote_ident', $columns))
        . ' FROM ' . quote_ident($table)
        . ' ORDER BY ' . implode(', ', array_map('quote_ident', $order));
    $result = $c->query($sql, MYSQLI_USE_RESULT);

    $ctx = hash_init('sha256');
    $rows = 0;
    while ($row = $result->fetch_row()) {
        foreach ($row as $value) {
            hash_update($ctx, $value === null ? "N;" : 'S' . strlen($value) . ':' . $value . ';');
        }
        hash_update($ctx, "\n");
        $rows++;
    }
    $result->free();
    return "$rows rows, sha256 " . hash_final($ctx);
}

/**
 * Snapshot of one database for before/after comparison. Covers exactly SNAPSHOT_COVERS.
 * The trial marker table is excluded. References to the database's own name inside
 * definitions are normalised, so the copy and the original can be compared.
 */
function db_snapshot(string $database): array
{
    $c = db($database);
    $skip = "'" . MARKER_TABLE . "'";
    $queries = [
        'database charset/collation' =>
            "SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME
             FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()",
        'tables' =>
            "SELECT TABLE_NAME, TABLE_TYPE, ENGINE, ROW_FORMAT, TABLE_COLLATION, CREATE_OPTIONS, TABLE_COMMENT
             FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME <> $skip
             ORDER BY TABLE_NAME",
        'columns' =>
            "SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA,
                    CHARACTER_SET_NAME, COLLATION_NAME, COLUMN_COMMENT, IS_GENERATED, GENERATION_EXPRESSION
             FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME <> $skip
             ORDER BY TABLE_NAME, ORDINAL_POSITION",
        'indexes' =>
            "SELECT TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE, SUB_PART, NULLABLE, INDEX_TYPE, COLLATION
             FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME <> $skip
             ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX",
        'constraints' =>
            "SELECT TABLE_NAME, CONSTRAINT_NAME, CONSTRAINT_TYPE
             FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME <> $skip
             ORDER BY TABLE_NAME, CONSTRAINT_NAME, CONSTRAINT_TYPE",
        'foreign-key rules' =>
            "SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME, UNIQUE_CONSTRAINT_NAME,
                    MATCH_OPTION, UPDATE_RULE, DELETE_RULE
             FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()
             ORDER BY TABLE_NAME, CONSTRAINT_NAME",
        'foreign-key columns' =>
            "SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, ORDINAL_POSITION, POSITION_IN_UNIQUE_CONSTRAINT,
                    (REFERENCED_TABLE_SCHEMA = DATABASE()) AS same_database,
                    REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION",
        'check constraints' =>
            "SELECT TABLE_NAME, CONSTRAINT_NAME, CHECK_CLAUSE
             FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()
             ORDER BY TABLE_NAME, CONSTRAINT_NAME",
        'views' =>
            "SELECT TABLE_NAME, VIEW_DEFINITION, CHECK_OPTION, IS_UPDATABLE, DEFINER, SECURITY_TYPE
             FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME",
        'triggers' =>
            "SELECT TRIGGER_NAME, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_ORDER, ACTION_TIMING,
                    ACTION_STATEMENT, SQL_MODE, DEFINER
             FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()
             ORDER BY EVENT_OBJECT_TABLE, TRIGGER_NAME",
        'stored routines' =>
            "SELECT ROUTINE_NAME, ROUTINE_TYPE, DTD_IDENTIFIER, ROUTINE_DEFINITION, IS_DETERMINISTIC,
                    SQL_DATA_ACCESS, SECURITY_TYPE, SQL_MODE, DEFINER
             FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()
             ORDER BY ROUTINE_TYPE, ROUTINE_NAME",
        'routine parameters' =>
            "SELECT SPECIFIC_NAME, ORDINAL_POSITION, PARAMETER_MODE, PARAMETER_NAME, DTD_IDENTIFIER
             FROM information_schema.PARAMETERS WHERE SPECIFIC_SCHEMA = DATABASE()
             ORDER BY SPECIFIC_NAME, ORDINAL_POSITION",
        'events' =>
            "SELECT EVENT_NAME, EVENT_DEFINITION, EVENT_TYPE, EXECUTE_AT, INTERVAL_VALUE, INTERVAL_FIELD,
                    STATUS, ON_COMPLETION, SQL_MODE, DEFINER
             FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE() ORDER BY EVENT_NAME",
    ];

    $snapshot = ['structure' => [], 'data' => []];
    foreach ($queries as $label => $sql) {
        $rows = $c->query($sql)->fetch_all();
        $json = json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        // Views/routines may name their own database; normalise so copy and original compare equal.
        $json = str_replace(quote_ident($database), '`<db>`', $json);
        $snapshot['structure'][$label] = count($rows) . ' item(s), sha256 ' . hash('sha256', $json);
    }

    $tables = $c->query(
        "SELECT TABLE_NAME FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME <> $skip
         ORDER BY TABLE_NAME"
    )->fetch_all();
    foreach (array_column($tables, 0) as $table) {
        try {
            $snapshot['data'][$table] = table_content($c, $table);
        } catch (Throwable $e) {
            throw new RuntimeException("Could not verify the contents of `$database`.`$table`: " . $e->getMessage());
        }
    }

    $c->close();
    return $snapshot;
}

/** Human-readable list of what differs between two snapshots. */
function snapshot_diff(array $before, array $after): array
{
    $diff = [];
    foreach (['structure', 'data'] as $kind) {
        $keys = array_unique(array_merge(array_keys($before[$kind]), array_keys($after[$kind])));
        foreach ($keys as $key) {
            $b = $before[$kind][$key] ?? '(absent)';
            $a = $after[$kind][$key] ?? '(absent)';
            if ($a !== $b) {
                $diff[] = ($kind === 'data' ? "table $key" : $key) . ": $b  ->  $a";
            }
        }
    }
    return $diff;
}

/** SHA-256 of the pre-existing account rows (all original columns), read in id order. */
function accounts_fingerprint(mysqli $c, array $ids): string
{
    if (!$ids) {
        return 'none';
    }
    $list = implode(',', array_map('intval', $ids));
    $result = $c->query(
        "SELECT id, firstname, lastname, email, phone, password, role, created_at
         FROM user_info WHERE id IN ($list) ORDER BY id"
    );
    $ctx = hash_init('sha256');
    $rows = 0;
    while ($row = $result->fetch_row()) {
        foreach ($row as $value) {
            hash_update($ctx, $value === null ? "N;" : 'S' . strlen($value) . ':' . $value . ';');
        }
        $rows++;
    }
    if ($rows !== count($ids)) {
        return "missing rows ($rows of " . count($ids) . ')';
    }
    return hash_final($ctx);
}

function account_ids(mysqli $c): array
{
    return array_map('intval', array_column($c->query('SELECT id FROM user_info ORDER BY id')->fetch_all(), 0));
}

function existing_system_emails(mysqli $c): array
{
    $emails = array_column(ACCOUNTS, 'email');
    $in = implode(',', array_fill(0, count($emails), '?'));
    $stmt = $c->prepare("SELECT LOWER(email) FROM user_info WHERE LOWER(email) IN ($in)");
    $stmt->bind_param(str_repeat('s', count($emails)), ...$emails);
    $stmt->execute();
    return array_column($stmt->get_result()->fetch_all(), 0);
}

/**
 * Run every migration file, in order, against $database through the mysql client, which stops at the
 * first error. Returns the plaintext temporary passwords of accounts this run actually
 * created (empty when they already existed).
 */
function migrate(string $database): array
{
    global $MODE;

    // In trial mode the migration may only ever target the copy.
    if ($MODE === '--trial' && $database !== TRIAL_DB) {
        fail("Trial mode tried to migrate `$database`; only `" . TRIAL_DB . '` is allowed.');
    }

    // Every file is validated before any of them runs. A file may not switch database, act on
    // a whole database, name any other database, use client commands, or remove/rename/rewrite anything.
    $schemas = all_schemas();
    $files = [];
    foreach (MIGRATION_FILES as $name) {
        $sql = file_get_contents(MIGRATIONS_DIR . '/' . $name);
        if ($sql === false || $sql === '') {
            fail("Migration file $name is missing or empty.");
        }
        $problems = validate_migration_sql($sql, $schemas);
        if ($problems) {
            fail("Migration $name was rejected:\n  - " . implode("\n  - ", $problems));
        }
        $files[$name] = $sql;
    }

    $c = db($database);
    $before = existing_system_emails($c);
    $c->close();

    $passwords = [];
    $set = '';
    foreach (ACCOUNTS as $key => $account) {
        $plain = temp_password();
        if (!in_array($account['email'], $before, true)) {
            $passwords[$key] = $plain;           // reported only if this run creates the account
        }
        $hash = password_hash($plain, PASSWORD_DEFAULT);
        if (!preg_match('~^\$2y\$\d\d\$[./A-Za-z0-9]{53}$~', $hash)) {
            fail('Unexpected password hash format. Nothing was changed.');
        }
        $set .= "SET @hash_$key = '$hash';\n";   // bcrypt alphabet is safe inside quotes
    }

    // Files run in order, each in its own client session, through stdin (never the command
    // line). The guard stops the client before anything else runs if it is connected to any
    // database other than $database. Only migration 001 receives the password hashes.
    $out = '';
    foreach ($files as $name => $sql) {
        $prefix = target_guard_sql($database) . (str_starts_with($name, '001_') ? $set : '');
        [$code, $fileOut, $err] = run_process(mysql_cmd($database, ['--table', '--show-warnings']), $prefix . $sql);
        if ($code !== 0) {
            unset($set);
            fail("Migration $name stopped with an error on `$database`:\n" . trim($err) . "\n\n"
                . "Earlier migration files completed. In $name, Part B (data) runs in one transaction,\n"
                . "so none of its data changes were kept. Structure steps that finished before the\n"
                . "error remain; they only add things and are skipped when the run is repeated.");
        }
        $out .= "--- $name\n" . trim($fileOut) . "\n";
    }
    unset($set);

    $c = db($database);
    $after = existing_system_emails($c);
    $c->close();
    foreach (array_keys($passwords) as $key) {
        if (!in_array(ACCOUNTS[$key]['email'], $after, true)) {
            fail('Account ' . ACCOUNTS[$key]['email'] . ' was not created.');
        }
    }

    say(trim($out));
    return $passwords;
}

/**
 * Shutdown cleanup for the trial copy. Drops `nicoledb_migration_test` only when it holds
 * this run's marker token, or when it is still completely empty (created by this run a
 * moment ago, before the marker was written). Anything else is left alone with a warning.
 * Never touches any other database.
 */
function cleanup_trial_copy(string $token): void
{
    try {
        if (!database_exists(TRIAL_DB)) {
            return;
        }
        $c = db(TRIAL_DB);
        $tables = (int) $c->query(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
        )->fetch_row()[0];
        $marker = $c->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . MARKER_TABLE . "'"
        )->fetch_row()[0];
        $ours = false;
        if ((int) $marker === 1) {
            $stmt = $c->prepare('SELECT COUNT(*) FROM ' . quote_ident(MARKER_TABLE) . ' WHERE token = ?');
            $stmt->bind_param('s', $token);
            $stmt->execute();
            $ours = (int) $stmt->get_result()->fetch_row()[0] === 1;
        }
        $c->close();

        if ($ours || $tables === 0) {
            $root = db('');
            $root->query('DROP DATABASE ' . quote_ident(TRIAL_DB));
            $root->close();
            say('Trial copy `' . TRIAL_DB . '` removed.');
        } else {
            fwrite(STDERR, 'WARNING: `' . TRIAL_DB . '` does not carry this run\'s marker, so it was NOT dropped.'
                . PHP_EOL . 'Check it in phpMyAdmin. `' . EXPECTED_APP_DB . '` is not affected.' . PHP_EOL);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'WARNING: could not clean up `' . TRIAL_DB . '`: ' . $e->getMessage()
            . PHP_EOL . 'Remove it in phpMyAdmin. `' . EXPECTED_APP_DB . '` is not affected.' . PHP_EOL);
    }
}


/* ===========================================================================
 * TRIAL: copy nicoledb -> nicoledb_migration_test, migrate the copy twice,
 * verify, then drop the copy. nicoledb itself is only read.
 * ========================================================================= */

if ($MODE === '--trial') {
    say('The snapshot compares:');
    foreach (SNAPSHOT_COVERS as $item) {
        say('  + ' . $item);
    }
    say('It does not compare:');
    foreach (SNAPSHOT_DOES_NOT_COVER as $item) {
        say('  - ' . $item);
    }
    say();

    // Never reuse or overwrite an existing database.
    if (database_exists(TRIAL_DB)) {
        fail('`' . TRIAL_DB . '` already exists. It was not created by this run, so it will not be touched.');
    }

    say('1/8 Snapshot of `' . $APP_DB . '` (read-only)...');
    $app_before = db_snapshot($APP_DB);

    say('2/8 Backing up `' . $APP_DB . '` (read-only)...');
    $dump = backup($APP_DB);
    say('    ' . $dump);

    say('3/8 Creating `' . TRIAL_DB . '`...');
    $token = bin2hex(random_bytes(16));
    $root = db('');
    // No IF NOT EXISTS: if the name appeared since the check above, this fails, no cleanup
    // is registered, and nothing is dropped.
    $root->query('CREATE DATABASE ' . quote_ident(TRIAL_DB) . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
    $root->close();
    register_shutdown_function('cleanup_trial_copy', $token);   // runs on every exit path

    $c = db(TRIAL_DB);
    $c->query('CREATE TABLE ' . quote_ident(MARKER_TABLE) . ' (token CHAR(32) NOT NULL) ENGINE=InnoDB');
    $stmt = $c->prepare('INSERT INTO ' . quote_ident(MARKER_TABLE) . ' (token) VALUES (?)');
    $stmt->bind_param('s', $token);
    $stmt->execute();
    $c->close();

    say('4/8 Loading the backup into `' . TRIAL_DB . '`...');
    [$code, , $err] = run_process(mysql_cmd(TRIAL_DB), target_guard_sql(TRIAL_DB) . file_get_contents($dump));
    if ($code !== 0) {
        fail('Could not load the backup into `' . TRIAL_DB . '`: ' . trim($err));
    }
    $copy_diff = snapshot_diff($app_before, db_snapshot(TRIAL_DB));
    if ($copy_diff) {
        fail("The copy does not match `$APP_DB` after loading:\n  " . implode("\n  ", $copy_diff));
    }
    say('    Copy matches `' . $APP_DB . '`.');

    $c = db(TRIAL_DB);
    $old_ids = account_ids($c);
    $old_accounts = accounts_fingerprint($c, $old_ids);
    $c->close();

    say('5/8 First run on the copy...');
    $first = migrate(TRIAL_DB);
    say('    Accounts created: ' . count($first) . ' of 3 (passwords are never shown in trial mode)');
    if (count($first) !== 3) {
        fail('Expected the first run to create 3 accounts.');
    }
    unset($first);
    $after_first = db_snapshot(TRIAL_DB);

    say('6/8 Second run on the copy (must succeed and change nothing)...');
    $second = migrate(TRIAL_DB);
    $changes = snapshot_diff($after_first, db_snapshot(TRIAL_DB));
    if ($second || $changes) {
        fail("The second run changed the copy, so the migration is not safely re-runnable:\n  "
            . implode("\n  ", $changes ?: ['accounts were created again']));
    }
    say('    No difference in anything the snapshot compares.');

    say('7/8 Checking the existing accounts on the copy...');
    $c = db(TRIAL_DB);
    $same = accounts_fingerprint($c, $old_ids) === $old_accounts;
    $c->close();
    if (!$same) {
        fail('Existing account data changed on the copy.');
    }
    say('    ' . count($old_ids) . ' existing account(s) unchanged.');

    say('8/8 Confirming `' . $APP_DB . '` was not modified...');
    $app_changes = snapshot_diff($app_before, db_snapshot($APP_DB));
    if ($app_changes) {
        fail('`' . $APP_DB . "` differs from when the trial started:\n  " . implode("\n  ", $app_changes)
            . "\nThe trial only reads it; this usually means the app was used during the trial.");
    }
    say('    `' . $APP_DB . '` is identical to before the trial, in everything the snapshot compares.');

    say(PHP_EOL . 'TRIAL PASSED.');
    exit(0);   // cleanup_trial_copy() removes the copy
}


/* ===========================================================================
 * APPLY: real run on nicoledb (only with --apply and a typed confirmation).
 * This mode contains no DROP of any kind.
 * ========================================================================= */

say('This will run migrations ' . implode(', ', MIGRATION_FILES) . ' on `' . $APP_DB . '`.');
say('They add columns, tables, roles, permissions, settings, categories and three accounts. Nothing is deleted.');
fwrite(STDOUT, 'Type APPLY to continue: ');
if (trim((string) fgets(STDIN)) !== 'APPLY') {
    fail('Cancelled. Nothing was changed.', 0);
}

say('1/3 Backing up `' . $APP_DB . '`...');
$dump = backup($APP_DB);
say('    ' . $dump);

$c = db($APP_DB);
$old_ids = account_ids($c);
$old_accounts = accounts_fingerprint($c, $old_ids);
$c->close();

say('2/3 Running the migrations...');
$passwords = migrate($APP_DB);

$c = db($APP_DB);
$same = accounts_fingerprint($c, $old_ids) === $old_accounts;
$c->close();
say('3/3 Existing accounts unchanged: ' . ($same ? 'yes' : 'NO, restore from ' . $dump));

if (!$passwords) {
    say(PHP_EOL . 'No accounts were created (they already exist), so there are no new temporary passwords.');
    exit(0);
}

say(PHP_EOL . str_repeat('=', 68));
say(' TEMPORARY PASSWORDS: shown once, stored nowhere');
say(' Each account must set a new password at first login.');
say(' Do not paste these into chats, tickets, files or screenshots.');
say(str_repeat('=', 68));
foreach ($passwords as $key => $plain) {
    say(sprintf('  %-12s %-26s %s', ACCOUNTS[$key]['role'], ACCOUNTS[$key]['email'], $plain));
}
say(str_repeat('=', 68));
say(' Clear this terminal (cls) after you have stored them safely.');
$passwords = [];
