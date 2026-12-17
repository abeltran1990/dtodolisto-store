<?php
// Version 2.2.0
//
// The mysqli Database class. Moved out of functions.php 2026-10-24 unchanged;
// functions.php still loads it, so every existing entry point keeps working.
// 2.1.0 adds multiQuery() for modules/migrations.php.
// 2.2.0 logs one line per failure, through logFailure(): the method, MySQL's
// error code and SQLSTATE, the message, the query and its parameter types,
// and the code that called the method. Before, only MySQL's message was
// logged, often twice. Return values are unchanged: the query methods still
// return their empty result ([], null, false) on a failure instead of
// throwing, because their `finally` blocks return.

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

class Database {

    const LOG_QUERY_MAX = 500; // characters of the query kept in a log line

    private $connection;
    private $servername;
    private $port;
    private $username;
    private $password;
    private $dbname;
    private $longlived;
    private $insert_id;
    private $affected_rows;

    public function __construct($credentials) {
        if (!isset($credentials)) {
            throw new \InvalidArgumentException('Invalid Credentials');
        }
        $this->servername = $credentials->servername;
        $this->username = $credentials->username;
        $this->password = $credentials->password;
        $this->dbname = $credentials->dbname;
        $this->port = (isset($credentials->port) ? $credentials->port : '3306');
        $this->longlived = false;
    }

    public function setConnection($conn) {
        $this->connection = $conn;
    }

    public function setLongLived($status) {
        $this->longlived = $status;
    }

    public function connect() {

        if (isset($this->connection)) {
            return $this->connection;
        }

        // Create connection
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $conn = new mysqli($this->servername, $this->username, $this->password, $this->dbname, $this->port);

        // Check connection
        if ($conn->connect_error) {
            throw new \Exception("Connection failed: " . $conn->connect_error);
        }

        $conn->set_charset('utf8mb4');
        $this->connection = $conn;
    }

    public function disconnect() {
        if (isset($this->connection) && !$this->longlived) {
            $this->connection->close();
            $this->connection = null;
        }
    }

    public function select($query) {
        try {
            $this->connect();
            $result = $this->connection->query($query);
            if ($result && $result->num_rows > 0) {
                $records = [];
                while ($row = $result->fetch_assoc()) {
                    $records[] = (object)$row;
                }
                return $records;
            }
            return [];
        } catch (Exception $e) {
            $this->logFailure(__FUNCTION__, $e, $query);
            throw $e;
        } finally {
            if (isset($this->connection) && !$this->longlived) {
                $this->disconnect();
            }
        }
    }

    /**
     * Run a script of several statements separated by ';' (mysqli::multi_query),
     * e.g. a migration file. Result sets are discarded. $completed counts the
     * statements that finished, so a caller still has the count when a later
     * one throws.
     */
    public function multiQuery($query, &$completed = 0) {
        $completed = 0;
        try {
            $this->connect();
            $this->connection->multi_query($query);
            do {
                $completed++;
                if ($result = $this->connection->store_result()) {
                    $result->free();
                }
            } while ($this->connection->more_results() && $this->connection->next_result());
            return true;
        } catch (Exception $e) {
            $this->logFailure(__FUNCTION__, $e, $query, '', "after {$completed} statement(s)");
            throw $e;
        } finally {
            if (isset($this->connection) && !$this->longlived) {
                $this->disconnect();
            }
        }
    }

    public function preparedQuery($query, $type = '', $params = []) {
        $records = [];
        try {
            $type = str_replace(" ", "", $type); // Removes spaces from the type string
            $this->connect();
            $stmt = $this->connection->prepare($query);
            if ($type != null && $params != null) {
                $bind_result = $stmt->bind_param($type, ...$params);
                if (!$bind_result) {
                    $this->logFailure(__FUNCTION__, $stmt, $query, $type);
                }
            }

            if ($stmt === false) {
                $this->logFailure(__FUNCTION__, $this->connection, $query, $type);
                return;
            }

            $stmt->execute();
            if ($stmt->error) {
                $this->logFailure(__FUNCTION__, $stmt, $query, $type);
            }
            $result = $stmt->get_result();

            if ($result && $result->num_rows > 0) {
                while ($row = $result->fetch_assoc()) {
                    $records[] = (object)$row;
                }
            }
            $stmt->close();
        } catch (Exception $e) {
            $this->logFailure(__FUNCTION__, $e, $query, $type);
            if (!$this->longlived) {
                $this->disconnect();
            }
            throw $e;
        } finally {
            if (isset($this->connection) && !$this->longlived) {
                $this->disconnect();
            }
            return $records;
        }
    }

    public function preparedQueryV2($query, $paramArray = []) {
        $type = '';
        $params = [];
        $records = [];
        foreach($paramArray as $param) {
            $params[] = $param[0];
            $type .= $param[1];
        }

        try {
            $this->connect();
            $stmt = $this->connection->prepare($query);
            if($type != null && $params != null){
                $bind_result = $stmt->bind_param($type, ...$params);
                if (!$bind_result) {
                    $this->logFailure(__FUNCTION__, $stmt, $query, $type);
                }
            }

            if ($stmt === false) {
                $this->logFailure(__FUNCTION__, $this->connection, $query, $type);
                return;
            }

            $stmt->execute();
            if ($stmt->error) {
                $this->logFailure(__FUNCTION__, $stmt, $query, $type);
            }
            $result = $stmt->get_result();

            if ($result && $result->num_rows > 0) {
                while($row = $result->fetch_assoc()) {
                    $records[] = (object) $row;
                }
            }
            $stmt->close();
        } catch(Exception $e) {
            $this->logFailure(__FUNCTION__, $e, $query, $type);
            if (!$this->longlived) {
                $this->disconnect();
            }
            throw $e;
        } finally {
            if (isset($this->connection) && !$this->longlived) {
                $this->disconnect();
            }
            return $records;
        }
    }

    public function fetch($query, $type = '', $params = []) {
        $records = null;
        try {
            $type = str_replace(" ", "", $type); // Removes spaces from the type string
            $this->connect();
            $stmt = $this->connection->prepare($query);
            if ($type != null && $params != null) {
                $bind_result = $stmt->bind_param($type, ...$params);
                if (!$bind_result) {
                    $this->logFailure(__FUNCTION__, $stmt, $query, $type);
                }
            }

            if ($stmt === false) {
                $this->logFailure(__FUNCTION__, $this->connection, $query, $type);
                return;
            }

            $stmt->execute();
            if ($stmt->error) {
                $this->logFailure(__FUNCTION__, $stmt, $query, $type);
                return;
            }
            $result = $stmt->get_result();

            if ($result && $result->num_rows > 0) {
                $row = $result->fetch_assoc();
                $records = (object)$row;
            } else {
                $records = null;
            }
            $stmt->close();
        } catch (Exception $e) {
            $this->logFailure(__FUNCTION__, $e, $query, $type);
            if (!$this->longlived) {
                $this->disconnect();
            }
            throw $e;
        } finally {
            if (isset($this->connection) && !$this->longlived) {
                $this->disconnect();
            }
            return $records;
        }
    }

    public function prepared($query, $type = '', $params = [], $execute = true) {
        $success = true;
        try {
            $type = str_replace(" ", "", $type); // Removes spaces from the type string
            $this->connect();
            $stmt = $this->connection->prepare($query);
            if ($type != null && $params != null) {
                $bind_result = $stmt->bind_param($type, ...$params);
                if (!$bind_result) {
                    $this->logFailure(__FUNCTION__, $stmt, $query, $type);
                }
            }

            if ($stmt === false) {
                $this->logFailure(__FUNCTION__, $this->connection, $query, $type);
                return;
            }

            if ($execute) {
                $result = $stmt->execute();
                if (isset($this->connection->insert_id)) {
                    $this->insert_id = $this->connection->insert_id;
                } else {
                    $this->insert_id = null;
                }
                if (isset($this->connection->affected_rows)) {
                    $this->affected_rows = $this->connection->affected_rows;
                } else {
                    $this->affected_rows = null;
                }
                $stmt->close();
                return $result;
            } else {
                return $stmt;
            }
        } catch (Exception $e) {
            $this->logFailure(__FUNCTION__, $e, $query, $type);
            $success = false;
            if (!$this->longlived) {
                $this->disconnect();
            }
            throw $e;
        } finally {
            if ($execute) {
                if (isset($this->connection) && !$this->longlived) {
                    $this->disconnect();
                }
                return $success;
            } else {
                return $stmt;
            }
        }
    }

    public function preparedV2($query, $paramArray = [], $execute = true) {
        $type = '';
        $params = [];
        foreach($paramArray as $param) {
            $params[] = $param[0];
            $type .= $param[1];
        }

        $success = true;
        try {
            $this->connect();
            $stmt = $this->connection->prepare($query);
            if($type != null && $params != null){
                $stmt->bind_param($type, ...$params);
            }

            if ($stmt === false) {
                $this->logFailure(__FUNCTION__, $this->connection, $query, $type);
                return;
            }

            if ($execute) {
                $result = $stmt->execute();
                if (isset($this->connection->insert_id)) {
                    $this->insert_id = $this->connection->insert_id;
                } else {
                    $this->insert_id = null;
                }
                if (isset($this->connection->affected_rows)) {
                    $this->affected_rows = $this->connection->affected_rows;
                } else {
                    $this->affected_rows = null;
                }
                $stmt->close();
                return $result;
            }
        } catch(Exception $e) {
            $this->logFailure(__FUNCTION__, $e, $query, $type);
            $success = false;
            if (!$this->longlived) {
                $this->disconnect();
            }
            throw $e;
        } finally {
            if ($execute) {
                if (isset($this->connection) && !$this->longlived) {
                    $this->disconnect();
                }
                return $success;
            }
            return $stmt;
        }
    }

    public function insert_id() {
        return $this->insert_id;
    }

    public function affected_rows() {
        return $this->affected_rows;
    }

    public function execute($stmt) {
        try {
            $result = $stmt->execute();
            return $result;
        } catch (Exception $e) {
            $success = false;
            $this->logFailure(__FUNCTION__, $e);
            throw $e;
        } finally {
        }
    }

    public function close($stmt) {
        $success = true;
        try {
            $stmt->close();
        } catch (Exception $e) {
            $success = false;
            if (!$this->longlived) {
                $this->disconnect();
            }
            $this->logFailure(__FUNCTION__, $e);
            throw $e;
        } finally {
            if (isset($this->connection) && !$this->longlived) {
                $this->disconnect();
            }
            return $success;
        }
    }

    public function escape_string($string) {
        try {
            if(isset($this->connection)) {
                return $this->connection->real_escape_string($string);
            } else {
                $this->connect();
                return $this->connection->real_escape_string($string);
            }
        }
        catch(Exception $e){
            $this->logFailure(__FUNCTION__, $e);
            return null;
        }
    }

    /**
     * One error_log line for a failed call:
     *
     *   Database::prepared failed: [1265/01000] Data truncated for column 'x' at row 1
     *     | INSERT INTO t (x) VALUES (?) | types s | called from controllers/a.php:12 A->b()
     *
     * $source is the exception, or the mysqli / mysqli_stmt whose errno,
     * sqlstate and error describe the failure. Parameter VALUES are never
     * logged - they can hold secrets and personal data - only their types.
     */
    private function logFailure($method, $source, $query = null, $types = '', $note = '') {
        $code = 0;
        $state = '';
        $message = '';
        if ($source instanceof \mysqli_sql_exception) {
            $code = $source->getCode();
            $state = $source->getSqlState();
            $message = $source->getMessage();
        } elseif ($source instanceof \Throwable) {
            $code = $source->getCode();
            $message = get_class($source) . ': ' . $source->getMessage();
        } elseif (is_object($source)) {
            $code = (int)($source->errno ?? 0);
            $state = (string)($source->sqlstate ?? '');
            $message = (string)($source->error ?? '');
        }

        $line = "Database::{$method} failed: [{$code}" . ($state !== '' ? "/{$state}" : '') . "] "
              . ($message !== '' ? $message : 'no error message');
        if ($note !== '') {
            $line .= " ({$note})";
        }
        if ($query !== null && $query !== '') {
            $sql = trim(preg_replace('/\s+/', ' ', (string)$query));
            if (strlen($sql) > self::LOG_QUERY_MAX) {
                $sql = substr($sql, 0, self::LOG_QUERY_MAX) . '...';
            }
            $line .= " | {$sql}";
        }
        if ((string)$types !== '') {
            $line .= " | types {$types}";
        }
        $caller = $this->caller();
        if ($caller !== '') {
            $line .= " | called from {$caller}";
        }
        error_log($line);
    }

    /** "file:line Class->method()" of the code that called into this class. */
    private function caller() {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12);
        foreach ($frames as $i => $frame) {
            if (!isset($frame['file']) || $frame['file'] === __FILE__) {
                continue;
            }
            $file = str_replace('\\', '/', $frame['file']);
            if (defined('_CFG_BASEDIR')) {
                $base = rtrim(str_replace('\\', '/', _CFG_BASEDIR), '/') . '/';
                if (strpos($file, $base) === 0) {
                    $file = substr($file, strlen($base));
                }
            }
            $where = $file . ':' . ($frame['line'] ?? '?');
            $outer = $frames[$i + 1] ?? null;
            if ($outer && isset($outer['function'])) {
                $where .= ' ' . (isset($outer['class']) ? $outer['class'] . ($outer['type'] ?? '::') : '') . $outer['function'] . '()';
            }
            return $where;
        }
        return '';
    }
}
