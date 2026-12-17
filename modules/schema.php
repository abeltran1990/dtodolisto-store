<?php
// Version 1.0.0
//
// Database schema snapshot, a base route in every project (modules/SHARED.md):
//
//     'GET::admin/backup-schema' => 'modules/schema.php::Schema->backup()',
//
// declared in the PROTECTED route class: the router admits a caller on the IP
// allowlist (_CFG_ALLOWED_PROTECTED_IPS), with no token. Methods here must not
// demand a token of their own - there is none to find.
//
// Replaces the per-project controllers/admin.php copies that Spaces and
// ShortURL used to carry.

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

class Schema {

    /**
     * Write a DDL snapshot of the main database ($connObj) to /db.
     *
     * Produces two files: <database>_<date>.sql for history, and schema.sql,
     * which always holds the latest and is the one tracked alongside the code.
     * AUTO_INCREMENT counters are left out so schema.sql only changes when the
     * schema does.
     *
     * @return AppResponse
     */
    function backup() {
        global $connObj, $_DBCredentials;

        try {
            $dbName = $_DBCredentials->dbname;
            $host   = $_DBCredentials->servername;

            $tablesResult = $connObj->select("SHOW FULL TABLES");
            if (empty($tablesResult)) {
                return new AppResponse(false, ['message' => 'No tables found in the database.', 'code' => 'NO_TABLES'], 500);
            }

            $sqlContent  = "/*\n";
            $sqlContent .= "MySQL Data Transfer\n";
            $sqlContent .= "Source Host: {$host}\n";
            $sqlContent .= "Source Database: {$dbName}\n";
            $sqlContent .= "Target Host: {$host}\n";
            $sqlContent .= "Target Database: {$dbName}\n";
            $sqlContent .= "Date: " . date('m/d/Y h:i:s A') . "\n";
            $sqlContent .= "*/\n\n";
            $sqlContent .= "SET FOREIGN_KEY_CHECKS=0;\n"; // Temporarily disable FK checks

            foreach ($tablesResult as $row) {
                // Columns are Tables_in_<database> and Table_type.
                [$table, $type] = array_values((array)$row);
                $isView = ($type === 'VIEW');

                $sqlContent .= "\n-- ----------------------------\n";
                $sqlContent .= "-- " . ($isView ? 'View' : 'Table') . " structure for {$table}\n";
                $sqlContent .= "-- ----------------------------\n";

                $createResult = $connObj->select("SHOW CREATE TABLE `" . str_replace('`', '``', $table) . "`");
                if (!empty($createResult)) {
                    $create = $isView ? $createResult[0]->{'Create View'} : $createResult[0]->{'Create Table'};
                    $sqlContent .= preg_replace('/ AUTO_INCREMENT=\d+/', '', $create) . ";\n";
                }
            }

            $sqlContent .= "\nSET FOREIGN_KEY_CHECKS=1;\n"; // Re-enable FK checks

            $backupDir = _CFG_BASEDIR . '/db';
            if (!is_dir($backupDir)) {
                mkdir($backupDir, 0755, true);
            }

            // A dated file for history, and a stable schema.sql for the repo.
            $datedPath = $backupDir . '/' . $dbName . '_' . date('Y-m-d_His') . '.sql';
            if (file_put_contents($datedPath, $sqlContent) === false) {
                error_log("Failed to write database backup to file: {$datedPath}");
                return new AppResponse(false, ['message' => 'Could not write ' . basename($datedPath) . ' to disk.', 'code' => 'BACKUP_WRITE_FAILED'], 500);
            }

            $latestPath = $backupDir . '/schema.sql';
            if (file_put_contents($latestPath, $sqlContent) === false) {
                error_log("Failed to write database backup to file: {$latestPath}");
                return new AppResponse(false, ['message' => 'Could not write schema.sql to disk.', 'code' => 'BACKUP_WRITE_FAILED'], 500);
            }

            return new AppResponse(true, [
                'message' => 'Database schema backup created successfully.',
                'file'    => basename($latestPath),
                'dated'   => basename($datedPath),
                'tables'  => count($tablesResult),
            ]);

        } catch (Exception $e) {
            error_log("Database backup failed: " . $e->getMessage());
            return new AppResponse(false, [
                'message' => 'An unexpected error occurred during database backup.',
                'code'    => 'BACKUP_FAILED',
                'details' => $e->getMessage(),
            ], 500);
        }
    }
}
