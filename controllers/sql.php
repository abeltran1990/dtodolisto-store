<?php
// Version 1.0.0
//
// DtlSql: prepared statements and transactions on the framework's own database
// connection ($connObj, modules/database.php). Used by controllers/storefront.php
// and controllers/changes.php (and by the CMS later).
//
// Why a wrapper and not Database's methods: Database::preparedQuery(), fetch()
// and preparedV2() swallow an exception in a `finally { return }`, so a failed
// INSERT inside a transaction would be logged and then ignored. Database has no
// transaction methods either. This class takes the mysqli connection that
// $connObj already holds (Database keeps it in a private property, read once
// by reflection) and lets exceptions through. No second connection is opened.
//
// Parameters are bound by PHP type: int/bool as i, float as d, everything else
// (strings, null) as s. Each request also sets the session time zone to
// -06:00 (Guatemala), as the prototype's PDO connection did, so NOW() is local.

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

class DtlSql {

    private $mysqli;
    private $inTx = false;
    private $lastId = 0;

    public function __construct(Database $framework) {
        $framework->connect();
        $prop = new ReflectionProperty(Database::class, 'connection');
        $this->mysqli = $prop->getValue($framework);
        $this->mysqli->query("SET time_zone = '-06:00'");
    }

    /** Every row of a query, as associative arrays. */
    public function all($sql, array $p = []) {
        $st = $this->prepareRun($sql, $p);
        $res = $st->get_result();
        $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
        $st->close();
        return $rows;
    }

    /** First row as an associative array, or null. */
    public function one($sql, array $p = []) {
        $rows = $this->all($sql, $p);
        return $rows ? $rows[0] : null;
    }

    /** First column of the first row, or null. */
    public function scalar($sql, array $p = []) {
        $row = $this->one($sql, $p);
        return $row ? reset($row) : null;
    }

    /** Runs a write. Returns the affected row count; the insert id is kept for insert(). */
    public function exec($sql, array $p = []) {
        $st = $this->prepareRun($sql, $p);
        $this->lastId = (int) $st->insert_id;
        $n = $st->affected_rows;
        $st->close();
        return $n;
    }

    /** Runs an INSERT and returns the new row's id. */
    public function insert($sql, array $p = []) {
        $this->exec($sql, $p);
        return $this->lastId;
    }

    public function begin() {
        $this->mysqli->begin_transaction();
        $this->inTx = true;
    }

    public function commit() {
        $this->mysqli->commit();
        $this->inTx = false;
    }

    public function rollback() {
        $this->mysqli->rollback();
        $this->inTx = false;
    }

    public function inTransaction() {
        return $this->inTx;
    }

    private function prepareRun($sql, array $p) {
        $st = $this->mysqli->prepare($sql);
        if ($p) {
            $types = '';
            foreach ($p as $v) {
                $types .= is_int($v) || is_bool($v) ? 'i' : (is_float($v) ? 'd' : 's');
            }
            $st->bind_param($types, ...array_values($p));
        }
        $st->execute();
        return $st;
    }
}
