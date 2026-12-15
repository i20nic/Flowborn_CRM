<?php
/**
 * Side-effect-free helpers for database/run_migrations.php and database/setup_dev_db.php.
 * Defining these functions touches no database and runs no process, so they can be
 * tested on their own. Command line only.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Run a program with an argument array (no shell involved).
 *
 * stdout and stderr go to private temporary files, not pipes, so the child can never
 * block on a full output pipe while we wait on the other stream: no deadlock, whatever
 * the output size. (Non-blocking pipe reads are not reliable on Windows.) stdin is still
 * a pipe; because the child never blocks on output, it keeps reading what we write.
 *
 * If $stdoutFile is given, stdout is written there instead (e.g. a backup file).
 * Returns [exitCode, stdout, stderr]. Temporary files are always removed.
 */
function run_process(array $cmd, ?string $stdin = null, ?string $stdoutFile = null): array
{
    $tmpOut = $stdoutFile === null ? tempnam(sys_get_temp_dir(), 'fbo') : null;
    $tmpErr = tempnam(sys_get_temp_dir(), 'fbe');
    if ($tmpErr === false || $tmpOut === false) {
        throw new RuntimeException('Could not create temporary files for process output.');
    }

    try {
        $spec = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutFile ?? $tmpOut, 'w'],
            2 => ['file', $tmpErr, 'w'],
        ];
        $proc = proc_open($cmd, $spec, $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException('Could not start ' . $cmd[0]);
        }
        if ($stdin !== null && $stdin !== '') {
            $written = 0;
            $length = strlen($stdin);
            while ($written < $length) {
                $n = fwrite($pipes[0], substr($stdin, $written, 65536));
                if ($n === false || $n === 0) {
                    break;   // child exited early; its exit code reports the error
                }
                $written += $n;
            }
        }
        fclose($pipes[0]);
        $code = proc_close($proc);

        $out = $tmpOut !== null ? (string) file_get_contents($tmpOut) : '';
        $err = (string) file_get_contents($tmpErr);
        return [$code, $out, $err];
    } finally {
        if ($tmpOut !== null && is_file($tmpOut)) {
            unlink($tmpOut);
        }
        if (is_file($tmpErr)) {
            unlink($tmpErr);
        }
    }
}

/** Remove SQL comments. Executable comments (/*! ... *‍/) are reported, not removed. */
function strip_sql_comments(string $sql): string
{
    $sql = preg_replace('~/\*(?!!).*?\*/~s', ' ', $sql);   // /* block */ (not /*! */)
    $sql = preg_replace('~^\s*(--|#).*$~m', '', $sql);     // whole-line -- and # comments
    $sql = preg_replace('~\s--\s.*$~m', '', $sql);         // trailing -- comments
    return $sql;
}

/**
 * Commands that switch database, act on a whole database, or are mysql-client
 * commands (the client would execute them even inside a piped file).
 * Shared by the migration check and the backup check.
 */
function database_level_problems(string $sql): array
{
    $rules = [
        '~\bUSE\s+[`\w]~i'                              => 'USE (switches the current database)',
        '~\b(CREATE|ALTER|DROP)\s+(DATABASE|SCHEMA)\b~i' => 'CREATE/ALTER/DROP DATABASE or SCHEMA',
        '~^\s*\\\\~m'                                   => 'mysql client backslash command (e.g. \\u, \\r, \\!)',
        '~^\s*(system|connect|source|tee|pager|charset|delimiter|warnings|nowarning|rehash)\b~im'
                                                        => 'mysql client command (system, connect, source, ...)',
    ];
    $problems = [];
    foreach ($rules as $pattern => $label) {
        if (preg_match($pattern, $sql)) {
            $problems[] = $label;
        }
    }
    return $problems;
}

/**
 * Validate the migration file before it is run.
 * $schemas: every database name on the server (the target included). Qualified names such
 * as other_db.table are rejected for all of them, so statements can only address the
 * database selected by the runner. information_schema is allowed (read-only metadata).
 * Returns a list of problems; empty means the file passed.
 */
function validate_migration_sql(string $sql, array $schemas): array
{
    $problems = [];

    if (strpos($sql, '/*!') !== false) {
        $problems[] = 'executable comment /*! ... */ (would run hidden SQL)';
    }

    $code = strip_sql_comments($sql);
    $problems = array_merge($problems, database_level_problems($code));

    // The migration needs no backslashes. Rejecting all of them also blocks client
    // commands written mid-line (e.g. "SELECT 1; \u other_db"), not only at line start.
    if (strpos($code, '\\') !== false) {
        $problems[] = 'backslash (could be a mysql client command such as \\u or \\!)';
    }

    // Additive-only migration: nothing may remove, rename or rewrite data or objects,
    // and nothing may touch server-wide state, accounts or files.
    $rules = [
        '~\bDROP\b~i'                       => 'DROP',
        '~\bTRUNCATE\b~i'                   => 'TRUNCATE',
        '~\bDELETE\s+FROM\b~i'              => 'DELETE FROM',
        '~\bRENAME\b~i'                     => 'RENAME',
        '~\bREPLACE\s+INTO\b~i'             => 'REPLACE INTO (deletes then inserts)',
        '~\bUPDATE\s+[`\w]+\s+SET\b~i'      => 'UPDATE ... SET (modifies existing rows)',
        '~\b(GRANT|REVOKE)\b~i'             => 'GRANT/REVOKE',
        '~\bCREATE\s+(USER|ROLE)\b~i'       => 'CREATE USER/ROLE (server accounts)',
        '~\bSET\s+(GLOBAL|PERSIST)\b~i'     => 'SET GLOBAL',
        '~@@GLOBAL\.~i'                     => '@@GLOBAL variable',
        '~\bLOAD\s+(DATA|XML)\b~i'          => 'LOAD DATA/XML (reads files)',
        '~\bINTO\s+(OUT|DUMP)FILE\b~i'      => 'INTO OUTFILE/DUMPFILE (writes files)',
        '~\bLOAD_FILE\s*\(~i'               => 'LOAD_FILE()',
        '~\b(SHUTDOWN|KILL|FLUSH|RESET|INSTALL|UNINSTALL)\b~i' => 'server administration command',
    ];
    foreach ($rules as $pattern => $label) {
        if (preg_match($pattern, $code)) {
            $problems[] = $label;
        }
    }

    // Database-qualified names: `db`.x or db.x for any database on the server.
    foreach ($schemas as $schema) {
        if (strcasecmp($schema, 'information_schema') === 0) {
            continue;
        }
        if (preg_match('~(?<![\w$])`?' . preg_quote($schema, '~') . '`?\s*\.~i', $code)) {
            $problems[] = "names another database directly: $schema.";
        }
    }

    return array_values(array_unique($problems));
}

/**
 * Validate a mysqldump file before loading it into the trial copy: it must not switch
 * databases or contain database-level or client commands, so it can only load into the
 * database the importer selects. (A dump legitimately contains DROP TABLE for its own
 * tables, so table-level statements are allowed here.)
 */
function validate_dump_sql(string $dump): array
{
    return database_level_problems($dump);
}

/**
 * SQL placed in front of everything the runner pipes into the mysql client. If the
 * client is connected to any database other than $expected, PREPARE fails on a table
 * that does not exist and the client stops before running anything else.
 */
function target_guard_sql(string $expected): string
{
    $quoted = "'" . str_replace("'", "''", $expected) . "'";
    return "SET @fb_guard = IF(DATABASE() <=> $quoted, 'DO 0',"
        . " 'SELECT 1 FROM fb_wrong_target_database_stop_here');\n"
        . "PREPARE fb_guard FROM @fb_guard;\n"
        . "EXECUTE fb_guard;\n"
        . "DEALLOCATE PREPARE fb_guard;\n";
}

/** 14 characters with at least one uppercase, lowercase, digit and special character. */
function temp_password(int $length = 14): string
{
    $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!@#$%^&*-_=+?'];
    $all = implode('', $sets);
    $chars = [];
    foreach ($sets as $set) {
        $chars[] = $set[random_int(0, strlen($set) - 1)];
    }
    while (count($chars) < $length) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    for ($i = count($chars) - 1; $i > 0; $i--) {   // Fisher–Yates shuffle with a CSPRNG
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}
