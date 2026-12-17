<?php
// Version 1.1.0
//
// Database migrations, base routes in every project (modules/SHARED.md):
//
//     'GET::admin/migrations'                 => 'modules/migrations.php::Migrations->status()',
//     'POST::admin/migrations'                => 'modules/migrations.php::Migrations->apply()',
//     'POST::admin/migrations/baseline/:file' => 'modules/migrations.php::Migrations->baseline(:file)',
//
// declared in the PROTECTED route class: the router admits a caller on the IP
// allowlist (_CFG_ALLOWED_PROTECTED_IPS), with no token.
//
// A migration is a .sql file in db/migrations. Files are applied in name order
// (names start with the date, YYYY-MM-DD_), each once. Every file applied is
// recorded in sys_migrations with a checksum of its content, so status() can
// tell what is pending and whether an applied file was edited afterwards.
//
// FIRST USE in a database whose migrations were run by hand: record those with
// baseline(<last file already run>) BEFORE apply(), or apply() would run them
// again. For that reason apply() refuses to start while migration files exist
// and sys_migrations does not.
//
// The POST routes need the header
//
//     X-Migrate-Database: <database name>
//
// It confirms which database is about to change. The CORS preflight in
// public/index.php does not allow that header, so a page on another origin
// open in a browser on an allowlisted machine cannot send it either.
//
// MySQL commits DDL statement by statement, so a file that fails part way
// leaves its earlier statements applied. apply() stops at that file, records
// nothing for it and reports how many of its statements ran. Finish or undo
// those by hand, then baseline() the file. DELIMITER (a mysql client command,
// not SQL) is not supported: such a file is refused before anything runs.
//
// Queries go through $connObj (modules/database.php 2.1.0 or later, for
// multiQuery()). It must be long-lived, as public/index.php makes it: the run
// lock (GET_LOCK) belongs to the connection.

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

class Migrations {

    const TABLE = 'sys_migrations';

    /**
     * What is applied, pending, edited since it was applied, or recorded but
     * no longer on disk. Read only.
     *
     * @return AppResponse
     */
    function status() {
        try {
            $state = $this->state();

            if (!$state['tracking']) {
                $message = $state['files']
                    ? 'sys_migrations does not exist yet. Record the migrations already run with POST admin/migrations/baseline/<file>, then apply the rest.'
                    : 'No migrations yet. POST admin/migrations creates sys_migrations.';
            } elseif ($state['pending']) {
                $message = count($state['pending']) . ' migration(s) pending.';
            } else {
                $message = 'Up to date.';
            }

            return new AppResponse(true, [
                'message'    => $message,
                'database'   => $state['database'],
                'tracking'   => $state['tracking'],
                'pending'    => $state['pending'],
                'applied'    => array_values($state['applied']),
                'changed'    => $state['changed'],
                'missing'    => $state['missing'],
                'outOfOrder' => $state['outOfOrder'],
            ]);
        } catch (Exception $e) {
            error_log("Migration status failed: " . $e->getMessage());
            return new AppResponse(false, ['message' => 'Could not read the migration status.', 'code' => 'MIGRATIONS_FAILED', 'details' => $e->getMessage()], 500);
        }
    }

    /**
     * Run every pending migration, in name order, stopping at the first
     * failure.
     *
     * @return AppResponse
     */
    function apply() {
        global $connObj;

        if ($refusal = $this->refuseUnconfirmed()) {
            return $refusal;
        }

        $lock = null;
        $done = [];
        try {
            if (!($lock = $this->lock())) {
                return new AppResponse(false, ['message' => 'Another migration run holds the lock on this database.', 'code' => 'MIGRATION_RUNNING'], 409);
            }

            $state = $this->state();
            if (!$state['tracking']) {
                if ($state['files']) {
                    return new AppResponse(false, [
                        'message' => 'sys_migrations does not exist, so it is unknown which migrations were already run by hand. Record those first with POST admin/migrations/baseline/<last file already run>.',
                        'code'    => 'NOT_BASELINED',
                        'files'   => array_keys($state['files']),
                    ], 409);
                }
                $this->createTable();
            }

            foreach ($state['pending'] as $file) {
                $sql = file_get_contents($state['files'][$file]);
                if (preg_match('/^\s*DELIMITER\s/mi', $sql)) {
                    return $this->stopped($done, $file, 0, 'DELIMITER is a mysql client command, not SQL. Run this file with the mysql client, then baseline it.', 'MIGRATION_UNSUPPORTED', 422);
                }
                // Comments after the last ';' are an empty statement: MariaDB
                // answers it with an extra result, MySQL with error 1065.
                $sql = preg_replace('~;(?:\s+|--[^\n]*|#[^\n]*|/\*.*?\*/)*\z~s', ';', $sql);

                $started   = hrtime(true);
                $completed = 0;
                try {
                    $connObj->multiQuery($sql, $completed);
                } catch (mysqli_sql_exception $e) {
                    $error = "Statement " . ($completed + 1) . ": " . $e->getMessage();
                    error_log("Migration {$file} failed after {$completed} statement(s): {$error}");
                    return $this->stopped($done, $file, $completed, $error, 'MIGRATION_FAILED', 500);
                }
                $ms = (int)round((hrtime(true) - $started) / 1e6);

                $this->record($file, $this->checksum($state['files'][$file]), 'applied', $ms);
                $done[] = ['file' => $file, 'statements' => $completed, 'ms' => $ms];
            }

            return new AppResponse(true, [
                'message'    => $done ? count($done) . ' migration(s) applied.' : 'Nothing to apply.',
                'database'   => $state['database'],
                'applied'    => $done,
                'changed'    => $state['changed'],
                'outOfOrder' => $state['outOfOrder'],
            ]);
        } catch (Exception $e) {
            error_log("Migration run failed: " . $e->getMessage());
            return new AppResponse(false, [
                'message' => 'The migration run failed.',
                'code'    => 'MIGRATIONS_FAILED',
                'details' => $e->getMessage(),
                'applied' => $done,
            ], 500);
        } finally {
            if ($lock) {
                $this->unlock($lock);
            }
        }
    }

    /**
     * Record every migration up to and including $file as already applied,
     * without running any of them. Files already recorded are left as they are.
     *
     * @param  string $file A file name in db/migrations, e.g. 2026-10-26_shared_auth.sql
     * @return AppResponse
     */
    function baseline($file = '') {
        if ($refusal = $this->refuseUnconfirmed()) {
            return $refusal;
        }

        $lock = null;
        try {
            if (!($lock = $this->lock())) {
                return new AppResponse(false, ['message' => 'Another migration run holds the lock on this database.', 'code' => 'MIGRATION_RUNNING'], 409);
            }

            $state = $this->state();
            if (!isset($state['files'][$file])) {
                return new AppResponse(false, ['message' => "No migration file named {$file}.", 'code' => 'MIGRATION_NOT_FOUND', 'files' => array_keys($state['files'])], 404);
            }

            $this->createTable();
            $recorded = [];
            foreach ($state['files'] as $name => $path) {
                if (strcmp($name, $file) > 0) {
                    break;
                }
                if (!isset($state['applied'][$name])) {
                    $this->record($name, $this->checksum($path), 'baseline', null);
                    $recorded[] = $name;
                }
            }

            return new AppResponse(true, [
                'message'  => count($recorded) . ' migration(s) recorded as already applied.',
                'database' => $state['database'],
                'recorded' => $recorded,
            ]);
        } catch (Exception $e) {
            error_log("Migration baseline failed: " . $e->getMessage());
            return new AppResponse(false, ['message' => 'Could not record the baseline.', 'code' => 'MIGRATIONS_FAILED', 'details' => $e->getMessage()], 500);
        } finally {
            if ($lock) {
                $this->unlock($lock);
            }
        }
    }

    /**
     * Counts for modules/health.php: whether sys_migrations exists and how
     * many files are pending.
     *
     * @return array {tracking, pending, changed}
     */
    function summary() {
        $state = $this->state();
        return [
            'tracking' => $state['tracking'],
            'pending'  => count($state['pending']),
            'changed'  => count($state['changed']),
        ];
    }

    /* ---- Internals -------------------------------------------------------- */

    /**
     * Migration files by name, in the order they are applied.
     *
     * @return array name => path
     */
    protected function files() {
        $files = [];
        foreach (glob(_CFG_BASEDIR . '/db/migrations/*.sql') ?: [] as $path) {
            $files[basename($path)] = $path;
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    protected function state() {
        global $connObj, $_DBCredentials;

        $files    = $this->files();
        $tracking = !empty($connObj->select("SHOW TABLES LIKE '" . self::TABLE . "'"));
        $applied  = [];
        if ($tracking) {
            foreach ($connObj->select("SELECT mig_File, mig_Checksum, mig_Method, mig_AppliedAt FROM `" . self::TABLE . "` ORDER BY mig_File") as $row) {
                $applied[$row->mig_File] = [
                    'file'      => $row->mig_File,
                    'method'    => $row->mig_Method,
                    'appliedAt' => $row->mig_AppliedAt,
                    'checksum'  => $row->mig_Checksum,
                ];
            }
        }

        $pending = array_values(array_diff(array_keys($files), array_keys($applied)));
        $last    = $applied ? max(array_keys($applied)) : null;

        $changed = [];
        foreach ($applied as $name => $row) {
            if (isset($files[$name]) && !hash_equals($row['checksum'], $this->checksum($files[$name]))) {
                $changed[] = $name;
            }
        }

        foreach ($applied as &$row) {
            unset($row['checksum']);
        }
        unset($row);

        return [
            'database'   => $_DBCredentials->dbname,
            'files'      => $files,
            'tracking'   => $tracking,
            'applied'    => $applied,
            'pending'    => $pending,
            'changed'    => $changed,
            'missing'    => array_values(array_diff(array_keys($applied), array_keys($files))),
            // Pending files named before the last one applied, typically from a
            // branch merged late. They still run; this is so it is noticed.
            'outOfOrder' => array_values(array_filter($pending, function ($name) use ($last) {
                return $last !== null && strcmp($name, $last) < 0;
            })),
        ];
    }

    protected function stopped($done, $file, $completed, $error, $code, $status) {
        return new AppResponse(false, [
            'message'             => "Stopped at {$file}. Earlier files in this run were applied and recorded.",
            'code'                => $code,
            'file'                => $file,
            'statementsCompleted' => $completed,
            'error'               => $error,
            'applied'             => $done,
        ], $status);
    }

    protected function refuseUnconfirmed() {
        global $_DBCredentials;
        $sent = isset($_SERVER['HTTP_X_MIGRATE_DATABASE']) ? trim($_SERVER['HTTP_X_MIGRATE_DATABASE']) : '';
        if ($sent === '' || !hash_equals((string)$_DBCredentials->dbname, $sent)) {
            return new AppResponse(false, [
                'message' => 'Send the header X-Migrate-Database with the name of the database this changes.',
                'code'    => 'CONFIRMATION_REQUIRED',
            ], 428);
        }
        return null;
    }

    protected function lock() {
        global $connObj, $_DBCredentials;
        $name = substr('migrations:' . $_DBCredentials->dbname, 0, 64);
        $rows = $connObj->select("SELECT GET_LOCK('" . $connObj->escape_string($name) . "', 0) AS got");
        return (isset($rows[0]) && $rows[0]->got == 1) ? $name : null;
    }

    protected function unlock($name) {
        global $connObj;
        try {
            $connObj->select("SELECT RELEASE_LOCK('" . $connObj->escape_string($name) . "') AS released");
        } catch (Exception $e) {
            // The lock goes with the connection when the request ends.
        }
    }

    protected function createTable() {
        global $connObj;
        $ok = $connObj->prepared("CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
            `mig_File` varchar(191) NOT NULL,
            `mig_Checksum` char(64) NOT NULL,
            `mig_Method` enum('applied','baseline') NOT NULL,
            `mig_AppliedAt` datetime NOT NULL,
            `mig_DurationMs` int unsigned DEFAULT NULL,
            PRIMARY KEY (`mig_File`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // prepared() logs a failure and returns false rather than throwing.
        if (!$ok) {
            throw new Exception('Could not create ' . self::TABLE . '; see the error log.');
        }
    }

    protected function record($file, $checksum, $method, $ms) {
        global $connObj;
        $ok = $connObj->prepared(
            "INSERT INTO `" . self::TABLE . "` (mig_File, mig_Checksum, mig_Method, mig_AppliedAt, mig_DurationMs) VALUES (?, ?, ?, ?, ?)",
            'ssssi',
            [$file, $checksum, $method, gmdate('Y-m-d H:i:s'), $ms]
        );
        if (!$ok) {
            throw new Exception("Could not record {$file} in " . self::TABLE . '; see the error log.');
        }
    }

    /**
     * sha256 over the file with line endings normalised to LF, so a CRLF
     * checkout of an applied file does not count as an edit.
     */
    protected function checksum($path) {
        return hash('sha256', str_replace("\r\n", "\n", file_get_contents($path)));
    }
}
