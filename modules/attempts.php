<?php
// Version 1.0.0
//
// ATTEMPTS - failed credential checks counted per caller, so guessing stops.
//
// The router (3.5.0) uses it for the routes a public class lists in `limits`
// and for its gates (modules/router/gate.php): a 401 from one of them counts
// as a failure, and a caller over the limit is answered 429 before the
// handler runs. Code outside the router may call it directly too.
//
//   Attempts::blocked($scope, $limit, $window)  seconds this caller must wait, or 0; counts nothing
//   Attempts::failed($scope, $limit, $window)   count one failure; seconds to wait if that reached the limit, or 0
//
// $scope names what is being guessed: a route key ('POST::apikey/token') or a
// gate ('gate GET::instructions'). One row in sec_attempts per scope and
// caller (getIp(), which honours _CFG_TRUSTED_PROXIES), both stored as they
// are, so an admin can find a caller's rows and delete them to let it in
// again before its window ends (db/migrations/*_shared_attempts.sql).
//
// Per caller only: a limit for everyone together would let anybody lock every
// integration out of a route by failing on purpose.
//
// Fixed windows: the first failure opens one of $window seconds; $limit
// failures within it block the caller until it ends. A success changes
// nothing. Defaults: _CFG_ATTEMPTS_LIMIT and _CFG_ATTEMPTS_WINDOW, else 10
// per 15 minutes.
//
// No database, or a database error: nothing is blocked. A limiter must never
// take the site down.
//
// Old rows: a window that started more than KEEP seconds ago (a day) is
// deleted. A project's daily job calls Attempts::purge() (Medea:
// cli/housekeeping.php); failed() also does it on one write in PURGE_EVERY,
// for a project without one. Attempts::stale() counts rows older than they
// should be, for a health check that the job runs.

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

class Attempts {

    const LIMIT  = 10;
    const WINDOW = 900;

    /** Windows that started longer ago than this are deleted (purge()). */
    const KEEP = 86400;

    /** One write in this many also deletes old windows. */
    const PURGE_EVERY = 50;

    /** att_Scope's length. */
    const SCOPE_MAX = 190;

    public static function blocked($scope, $limit = null, $window = null) {
        list($limit, $window) = self::settings($limit, $window);
        $row = self::row(self::scope($scope));
        return $row ? self::wait($row, $limit, $window) : 0;
    }

    public static function failed($scope, $limit = null, $window = null) {
        global $connObj;
        list($limit, $window) = self::settings($limit, $window);
        if (!self::available()) {
            return 0;
        }
        $scope  = self::scope($scope);
        $now    = date('Y-m-d H:i:s');
        $cutoff = date('Y-m-d H:i:s', time() - $window);
        try {
            // att_Count is assigned first, so it still sees the old window.
            $connObj->prepared("INSERT INTO sec_attempts (att_Scope, att_IP, att_WindowStart, att_Count, att_LastAt) VALUES (?, ?, ?, 1, ?)
                                ON DUPLICATE KEY UPDATE
                                    att_Count       = IF(att_WindowStart <= ?, 1, att_Count + 1),
                                    att_WindowStart = IF(att_WindowStart <= ?, VALUES(att_WindowStart), att_WindowStart),
                                    att_LastAt      = VALUES(att_LastAt)",
                               "ssssss", [$scope, self::client(), $now, $now, $cutoff, $cutoff]);
            if (random_int(1, self::PURGE_EVERY) === 1) {
                self::purge();
            }
        } catch (Throwable $e) {
            error_log('Attempts: ' . $e->getMessage());
            return 0;
        }
        $row = self::row($scope);
        return $row ? self::wait($row, $limit, $window) : 0;
    }

    /**
     * Delete windows that started more than KEEP seconds ago.
     *
     * @return int|null rows deleted; null without a database
     */
    public static function purge() {
        global $connObj;
        if (!self::available()) {
            return null;
        }
        $connObj->prepared("DELETE FROM sec_attempts WHERE att_WindowStart < ?", "s", [date('Y-m-d H:i:s', time() - self::KEEP)]);
        return (int)$connObj->affected_rows();
    }

    /**
     * Rows whose window started more than $seconds ago: with purge() run
     * daily, there should be none older than KEEP plus a day.
     *
     * @return array|null ['rows' => int, 'oldest' => datetime or null]; null without a database
     */
    public static function stale($seconds = null) {
        global $connObj;
        if (!self::available()) {
            return null;
        }
        $seconds = $seconds ?? (self::KEEP + 86400);
        $row = $connObj->fetch("SELECT COUNT(*) AS n, MIN(att_WindowStart) AS oldest FROM sec_attempts WHERE att_WindowStart < ?",
                               "s", [date('Y-m-d H:i:s', time() - (int)$seconds)]);
        return $row ? ['rows' => (int)$row->n, 'oldest' => $row->oldest] : null;
    }

    /** The caller, as stored in att_IP. */
    public static function client() {
        $ip = function_exists('getIp') ? (string)getIp() : (string)($_SERVER['REMOTE_ADDR'] ?? '');
        return substr($ip, 0, 45);
    }

    /** Seconds left in the window once its count has reached the limit; else 0. */
    private static function wait($row, $limit, $window) {
        $left = strtotime((string)$row->att_WindowStart) + $window - time();
        return (int)$row->att_Count >= $limit && $left > 0 ? $left : 0;
    }

    private static function row($scope) {
        global $connObj;
        if (!self::available()) {
            return null;
        }
        try {
            return $connObj->fetch("SELECT att_Count, att_WindowStart FROM sec_attempts WHERE att_Scope = ? AND att_IP = ?",
                                   "ss", [$scope, self::client()]) ?: null;
        } catch (Throwable $e) {
            error_log('Attempts: ' . $e->getMessage());
            return null;
        }
    }

    private static function scope($scope) {
        return mb_substr((string)$scope, 0, self::SCOPE_MAX);
    }

    private static function settings($limit, $window) {
        $limit  = $limit  ?? (defined('_CFG_ATTEMPTS_LIMIT')  ? _CFG_ATTEMPTS_LIMIT  : self::LIMIT);
        $window = $window ?? (defined('_CFG_ATTEMPTS_WINDOW') ? _CFG_ATTEMPTS_WINDOW : self::WINDOW);
        return [max(1, (int)$limit), max(1, (int)$window)];
    }

    private static function available() {
        global $connObj;
        return isset($connObj) && is_object($connObj) && method_exists($connObj, 'prepared');
    }
}
