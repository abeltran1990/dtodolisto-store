<?php
/**
 * modules/migrations.php against a real database server.
 *
 *   TEST_DB_HOST=127.0.0.1 TEST_DB_PORT=3306 TEST_DB_USER=root TEST_DB_PASS= php tests/migrations.php
 *
 * Skipped when TEST_DB_HOST is not set. The account needs CREATE and DROP: the
 * test makes its own database (mig_test_<random>) and drops it at the end, and
 * writes its migration files to a temporary folder. Point it at a local or
 * throwaway server, never at a shared one.
 */

error_reporting(E_ALL);
ini_set('display_errors', 1);

if (!getenv('TEST_DB_HOST')) {
    echo "TEST_DB_HOST not set - skipped.\n";
    exit(0);
}

$SRC = str_replace('\\', '/', dirname(__DIR__));
$TMP = str_replace('\\', '/', sys_get_temp_dir()) . '/mig_test_' . bin2hex(random_bytes(4));
mkdir($TMP . '/db/migrations', 0755, true);

define('_CFG_APPTYPE', 'TEST');
define('_CFG_BASEDIR', $TMP);
require $SRC . '/modules/database.php';
require $SRC . '/modules/response.php';
require $SRC . '/modules/migrations.php';

$dbName = basename($TMP);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$admin = new mysqli(getenv('TEST_DB_HOST'), getenv('TEST_DB_USER'), (string)getenv('TEST_DB_PASS'), null, (int)(getenv('TEST_DB_PORT') ?: 3306));
$admin->query("CREATE DATABASE `{$dbName}`");

$_DBCredentials = (object)[
    'servername' => getenv('TEST_DB_HOST'),
    'port'       => getenv('TEST_DB_PORT') ?: 3306,
    'username'   => getenv('TEST_DB_USER'),
    'password'   => (string)getenv('TEST_DB_PASS'),
    'dbname'     => $dbName,
];
// Long-lived, as public/index.php makes it.
$connObj = new Database($_DBCredentials);
$connObj->setLongLived(true);

$pass = 0;
$fail = 0;
function check($label, $ok, $detail = null) {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    {$label}\n"; }
    else     { $fail++; echo "  FAIL  {$label}" . ($detail !== null ? ': ' . json_encode($detail) : '') . "\n"; }
}
function migration($name, $sql) {
    file_put_contents(_CFG_BASEDIR . '/db/migrations/' . $name, $sql);
}
function payload($r) {
    return $r->success ? $r->data : $r->error;
}
function confirm($db) {
    $_SERVER['HTTP_X_MIGRATE_DATABASE'] = $db;
}

$m = new Migrations();

try {
    // An empty folder and no table: apply() just creates sys_migrations.
    confirm($dbName);
    $r = $m->apply();
    check('no files, no table: apply succeeds', $r->success && $r->code === 200, payload($r));
    check('no files, no table: sys_migrations created', $admin->query("SHOW TABLES FROM `{$dbName}` LIKE 'sys_migrations'")->num_rows === 1);
    $admin->query("DROP TABLE `{$dbName}`.sys_migrations");

    migration('2026-01-01_one.sql', "/* header */\nCREATE TABLE t1 (id int);\n");
    migration('2026-01-02_two.sql', "CREATE TABLE t2 (id int);\nINSERT INTO t2 VALUES (1),(2);\nSELECT * FROM t2;\n-- trailing comment\n");
    migration('2026-01-03_three.sql', "ALTER TABLE t2 ADD COLUMN name varchar(10);\r\n");

    $r = $m->status();
    check('status before tracking', $r->success && !$r->data->tracking && $r->data->pending === ['2026-01-01_one.sql', '2026-01-02_two.sql', '2026-01-03_three.sql'], payload($r));

    unset($_SERVER['HTTP_X_MIGRATE_DATABASE']);
    $r = $m->apply();
    check('apply without the header: 428', !$r->success && $r->code === 428, payload($r));
    confirm('some_other_db');
    $r = $m->apply();
    check('apply naming another database: 428', !$r->success && $r->code === 428, payload($r));
    $r = $m->baseline('2026-01-01_one.sql');
    check('baseline without the right header: 428', !$r->success && $r->code === 428, payload($r));

    confirm($dbName);
    $r = $m->apply();
    check('apply with files but no table: 409 NOT_BASELINED', !$r->success && $r->code === 409 && $r->error->code === 'NOT_BASELINED', payload($r));

    $r = $m->baseline('nope.sql');
    check('baseline of an unknown file: 404', !$r->success && $r->code === 404, payload($r));
    $r = $m->baseline('../2026-01-01_one.sql');
    check('baseline of a path: 404', !$r->success && $r->code === 404, payload($r));

    $admin->query("CREATE TABLE `{$dbName}`.t1 (id int)"); // what the "hand run" did
    $r = $m->baseline('2026-01-01_one.sql');
    check('baseline records only up to the file named', $r->success && $r->data->recorded === ['2026-01-01_one.sql'], payload($r));

    $r = $m->apply();
    check('apply runs the pending files in order', $r->success && array_column($r->data->applied, 'file') === ['2026-01-02_two.sql', '2026-01-03_three.sql'], payload($r));
    check('apply counts statements (comment after the last ; is fine)', $r->success && $r->data->applied[0]['statements'] === 3, payload($r));
    check('the migrations really ran', $admin->query("SELECT name FROM `{$dbName}`.t2")->num_rows === 2);

    $r = $m->status();
    check('status: up to date', $r->success && $r->data->tracking && $r->data->pending === [] && count($r->data->applied) === 3, payload($r));
    check('status: methods recorded', $r->success && array_column($r->data->applied, 'method') === ['baseline', 'applied', 'applied'], payload($r));

    $r = $m->apply();
    check('apply again: nothing to do', $r->success && $r->data->applied === [], payload($r));

    // CRLF and LF are the same file; a real edit is not.
    migration('2026-01-03_three.sql', "ALTER TABLE t2 ADD COLUMN name varchar(10);\n");
    $r = $m->status();
    check('CRLF -> LF is not an edit', $r->success && $r->data->changed === [], payload($r));
    migration('2026-01-02_two.sql', "CREATE TABLE t2 (id bigint);\n");
    $r = $m->status();
    check('an edited applied file is reported', $r->success && $r->data->changed === ['2026-01-02_two.sql'], payload($r));

    // Fails on its second statement: the first stays, nothing is recorded.
    migration('2026-01-04_four.sql', "CREATE TABLE t4 (id int);\nINSERT INTO no_such_table VALUES (1);\nCREATE TABLE t4b (id int);\n");
    migration('2026-01-05_five.sql', "CREATE TABLE t5 (id int);\n");
    $r = $m->apply();
    check('a failing file stops the run with 500', !$r->success && $r->code === 500 && $r->error->file === '2026-01-04_four.sql', payload($r));
    check('it reports the statements that completed', !$r->success && $r->error->statementsCompleted === 1, payload($r));
    check('the failed file is not recorded', $admin->query("SELECT 1 FROM `{$dbName}`.sys_migrations WHERE mig_File = '2026-01-04_four.sql'")->num_rows === 0);
    check('later files did not run', $admin->query("SHOW TABLES FROM `{$dbName}` LIKE 't5'")->num_rows === 0);
    check('the lock was released', (int)$admin->query("SELECT IS_FREE_LOCK('migrations:{$dbName}')")->fetch_row()[0] === 1);

    // Fixed by hand, then baselined: the run continues with five.
    $admin->query("CREATE TABLE `{$dbName}`.t4b (id int)");
    $r = $m->baseline('2026-01-04_four.sql');
    check('baseline after a hand fix', $r->success && $r->data->recorded === ['2026-01-04_four.sql'], payload($r));
    $r = $m->apply();
    check('apply continues after it', $r->success && array_column($r->data->applied, 'file') === ['2026-01-05_five.sql'], payload($r));

    migration('2026-01-06_six.sql', "DELIMITER //\nCREATE PROCEDURE p() BEGIN SELECT 1; END //\nDELIMITER ;\n");
    $r = $m->apply();
    check('DELIMITER is refused before anything runs: 422', !$r->success && $r->code === 422 && $r->error->statementsCompleted === 0, payload($r));
    unlink(_CFG_BASEDIR . '/db/migrations/2026-01-06_six.sql');

    migration('2025-12-31_late.sql', "CREATE TABLE tlate (id int);\n");
    $r = $m->status();
    check('a pending file older than the last applied is out of order', $r->success && $r->data->outOfOrder === ['2025-12-31_late.sql'], payload($r));
    unlink(_CFG_BASEDIR . '/db/migrations/2025-12-31_late.sql');

    unlink(_CFG_BASEDIR . '/db/migrations/2026-01-05_five.sql');
    $r = $m->status();
    check('a recorded file no longer on disk is missing', $r->success && $r->data->missing === ['2026-01-05_five.sql'], payload($r));

    // Another run holding the lock.
    $other = new mysqli(getenv('TEST_DB_HOST'), getenv('TEST_DB_USER'), (string)getenv('TEST_DB_PASS'), null, (int)(getenv('TEST_DB_PORT') ?: 3306));
    $other->query("SELECT GET_LOCK('migrations:{$dbName}', 0)");
    migration('2026-01-07_seven.sql', "CREATE TABLE t7 (id int);\n");
    $r = $m->apply();
    check('a second run while one holds the lock: 409', !$r->success && $r->code === 409 && $r->error->code === 'MIGRATION_RUNNING', payload($r));
    $other->close();

    $r = (new Migrations())->summary();
    check('summary for the health check', $r === ['tracking' => true, 'pending' => 1, 'changed' => 1], $r);
} finally {
    $connObj->setLongLived(false);
    $connObj->disconnect();
    $admin->query("DROP DATABASE IF EXISTS `{$dbName}`");
    foreach (glob($TMP . '/db/migrations/*') as $f) unlink($f);
    rmdir($TMP . '/db/migrations');
    rmdir($TMP . '/db');
    rmdir($TMP);
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
