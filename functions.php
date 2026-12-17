<?php
// Version 3.1.0 - email sending (sendHermesEmail()) moved to modules/email; 3.0.0 Database, AppResponse, getIp and APICall moved to the shared modules

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}


require_once __DIR__ . '/lib/vendor/autoload.php';

// Shared modules (see modules/SHARED.md). Kept in step with debrain-spaces,
// debrain-shorturl, debrain-media and debrain-quickapi through versions; never
// edited here alone.

require_once __DIR__ . '/modules/database.php';
require_once __DIR__ . '/modules/response.php';
require_once __DIR__ . '/modules/network.php';
require_once __DIR__ . '/modules/http.php';
require_once __DIR__ . '/modules/email/email.php';

/* ************************************************************************
*
*     Miscelaneous
*
************************************************************************* */

// Retrieves request headers
// This is just a sample, it hasn't been used for aything else beyond this
function getRequestHeaders() {
    $headers = apache_request_headers();
    foreach ($headers as $header => $value) {
        if ($header == 'API_KEY') {
            $APIKey = $value;
        }
    }
}

function generateRandomString($length = 10) {
    $characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $charactersLength = strlen($characters);
    $randomString = '';
    for ($i = 0; $i < $length; $i++) {
        $randomString .= $characters[rand(0, $charactersLength - 1)];
    }
    return $randomString;
}

function utf8($num) {
    if ($num <= 0x7F) return chr($num);
    if ($num <= 0x7FF) return chr(($num >> 6) + 192) . chr(($num & 63) + 128);
    if ($num <= 0xFFFF) return chr(($num >> 12) + 224) . chr((($num >> 6) & 63) + 128) . chr(($num & 63) + 128);
    if ($num <= 0x1FFFFF) return chr(($num >> 18) + 240) . chr((($num >> 12) & 63) + 128) . chr((($num >> 6) & 63) + 128) . chr(($num & 63) + 128);
    return '';
}

function getPreparedType($value): string {
    switch (gettype($value)) {
        case 'integer':
            return 'i';
            break;
        case 'double':
            return 'd';
            break;
        case 'boolean':
            return 'i';
            break;
        case 'string':
            return 's';
            break;
        default:
            return 's';
            break;
    }
}

function create($table, $data) {
    try {
        if (isset($data['password'])) {
            $password = encrypt($data['password']);
            $data['password'] = $password;
        }
        if (isset($data['applications'])) {
            unset($data['applications']);
        }
        if (isset($data['roles'])) {
            unset($data['roles']);
        }
        if (isset($data['newRoles'])) {
            unset($data['newRoles']);
        }

        $uuid = gen_uuid();

        $query = '';
        $typeParams = 's';
        $fields = 'id, ';
        $values = '?, ';
        $params = [];

        array_push($params, $uuid);

        foreach ($data as $key => $item) {
            $typeParams .= getPreparedType($item);
            array_push($params, $item);
            $values .= '?, ';
            $fields .= $key . ', ';
        }
        $query = "INSERT INTO " . $table . " ( " . trim($fields, ', ') . " ) VALUES (" . trim($values, ', ') . " );";

        // var_dump($query);
        // var_dump($params);
        // exit;

        global $connObj, $appLog;
        $result = $connObj->prepared($query, $typeParams, $params);

        if ($result) {

        }
        return $result;
    } catch (Exception $e) {
        return $e->getMessage();
    }
}

function getLastRowCreated($table) {
    try {
        global $connObj, $appLog;
        $sSQL = "SELECT *
                FROM " . $table . "
                ORDER BY createdAt DESC
                LIMIT 1;";
        $rows = $connObj->preparedQuery($sSQL, "s", []);

        // $return->success = true;
        // $return->data = ($rows && count($rows) > 0) ? $rows[0] : null;
        return ($rows && count($rows) > 0) ? $rows[0] : null;
    } catch (Exception $e) {
        return $e->getMessage();
    }
}

function createRelationship($table, $data) {
    try {
        $query = '';
        $typeParams = '';
        $fields = '';
        $values = '';
        $params = [];


        foreach ($data as $key => $item) {
            $typeParams .= getPreparedType($item);
            array_push($params, $item);
            $values .= '?, ';
            $fields .= $key . ', ';
        }
        $query = "INSERT INTO " . $table . " ( " . trim($fields, ', ') . " ) VALUES (" . trim($values, ', ') . " );";

        // var_dump($query);
        // var_dump($params);
        // exit;

        global $connObj, $appLog;
        $result = $connObj->prepared($query, $typeParams, $params);

        return $result;
    } catch (Exception $e) {
        return $e->getMessage();
    }
}

function update($table, $data) {
    if (isset($data['password'])) {
        validateCreatePassword($data['password']);

        $password = encrypt($data['password']);
        $data['password'] = $password;
    }
    if (isset($data['applications'])) {
        unset($data['applications']);
    }
    if (isset($data['roles'])) {
        unset($data['roles']);
    }
    if (isset($data['newRoles'])) {
        unset($data['newRoles']);
    }
    $query = '';
    $typeParams = '';
    $fields = '';
    $params = [];

    foreach ($data as $key => $item) {
        if ($key !== 'id') {
            array_push($params, $item);
            $fields .= $key . ' = ?, ';
            $typeParams .= getPreparedType($item);
        }
    }
    array_push($params, $data['id']);

    $query = "UPDATE " . $table . " SET " . trim($fields, ', ') . " WHERE id = ?;";

    global $connObj, $appLog;
    $result = $connObj->prepared($query, $typeParams . 's', $params);
    return $result;
}

function delete($table, $id) {
    $query = "DELETE FROM " . $table . " WHERE id = ?;";

    global $connObj, $appLog;
    $result = $connObj->prepared($query, 's', [$id]);

    return $result;
}

function updateRelationShip($table, $data, $conditions) {
    $query = '';
    $typeParams = '';
    $fields = '';
    $params = [];
    $validations = '';

    foreach ($data as $key => $item) {
        if ($key !== 'id') {
            array_push($params, $item);
            $fields .= $key . ' = ?, ';
            $typeParams .= getPreparedType($item);
        }
    }
    foreach ($conditions as $_i => $condition) {
        if ($_i !== 'id') {
            array_push($params, $condition);
            $validations .= $_i . ' = ? and ';
            $typeParams .= getPreparedType($condition);
        }
    }
    $query = "UPDATE " . $table . " SET " . trim($fields, ', ') . " WHERE " . trim($validations, 'and ') . ";";

    global $connObj, $appLog;
    $result = $connObj->prepared($query, $typeParams, $params);

    return $result;
}

function deleteRelationShip($table, $data) {
    $query = '';
    $typeParams = '';
    $fields = '';
    $params = [];

    foreach ($data as $key => $item) {
        if ($key !== 'id') {
            array_push($params, $item);
            $fields .= $key . ' = ? and ';
            $typeParams .= getPreparedType($item);
        }
    }

    $query = "DELETE FROM " . $table . " WHERE " . trim($fields, 'and ') . ";";

    global $connObj, $appLog;
    $result = $connObj->prepared($query, $typeParams, $params);

    return $result;
}

function getPaginationSQLString($data) {
    $page = isset($data['page']) ? $data['page'] : null;
    $page_size = isset($data['page_size']) ? $data['page_size'] : null;
    $total_pages = 1;
    $offset = null;
    $limit = null;

    $query = '';


    if ($page && $page_size) {
        $offset = 'offset ' . ($page - 1) * $page_size;
        $limit = 'limit ' . $page_size;
    }

    if ($limit && $offset) {
        $query = $limit . ' ' . $offset;
        return $query;
    }

    return $query;
}

function getSearchSQLString($data, $fields) {
    $query = '';
    if (isset($data['search'])) {
        $query = ' (';
        foreach ($fields as $index => $field) {
            if ($index > 0) {
                $query .= " or ";
            }
            $query .= $field . " like '%" . $data['search'] . "%' ";
        }
        $query .= ') ';
    }
    return $query;
}

function getCountTable($table, $where = [], $relations = [], $searchQuery = '') {
    try {
        $joins = '';

        if (count($relations) > 0) {
            foreach ($relations as $rel) {
                $joins .= $rel . ' ';
            }
        }


        global $connObj, $appLog;
        $sSQL = "SELECT
                    count(*) as total
                FROM " . $table;

        if ($joins) {
            $sSQL .= ' ' . $joins;
        }

        if (count($where) > 0) {
            $sSQL .= ' where ' . $where[0]['field'] . '=?';
        }

        if ($searchQuery && count($where) > 0) {
            $sSQL .= (strlen($searchQuery) > 0) ? ' AND ' . $searchQuery : '';
        } else {
            $sSQL .= (strlen($searchQuery) > 0) ? ' WHERE ' . $searchQuery : '';
        }

        $sSQL .= ';';

        // var_dump($sSQL);
        // exit;

        $rows = $connObj->preparedQuery($sSQL, "s", isset($where[0]['value']) ? [$where[0]['value']] : []);

        return $rows[0]->total ?? 0;
    } catch (Exception $e) {
        return 0;
    }
}

function validatePassword($password, $hash) {
    if (password_verify($password, $hash)) {
        return true;
    } else {
        return false;
    }
}

function validateCreatePassword($password) {
    // Check if password is at least 12 characters long
   if (strlen($password) < 12) {
       throw new Exception("Password must contain a minimum of twelve characters", 400);
   }

   // Check if password contains at least one lowercase letter
   if (!preg_match('/[a-z]/', $password)) {
       throw new Exception("Password must include one lower case letter", 400);
   }

   // Check if password contains at least one uppercase letter
   if (!preg_match('/[A-Z]/', $password)) {
       throw new Exception("Password must include one uppercase case letter", 400);
   }

   // Check if password contains at least one number
   if (!preg_match('/[0-9]/', $password)) {
       throw new Exception("Password must include one number", 400);
   }

   // Check if password contains at least one special character
   if (!preg_match('/[\W]/', $password)) {
       throw new Exception("Password contains at least one special character", 400);
   }

   // If all criteria are met, return true
   return true;
}

function sendSlackAlert($message, $type="ir") {

    if ($type == 'ir') {
        $url = _ENV_SLACK_IR_URL;
    } else {
        $url = _ENV_SLACK_NOTIFICATION_URL;
    }
    $curl = curl_init();

    curl_setopt_array($curl, array(
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 0,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS =>'{"text" : "'.$message.'"}',
        CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
    ));

    $response = curl_exec($curl);

    // echo $response;

}

function getMicrotime($format = "Y-m-d H:i:s") {

    $microtime = microtime(true);

    // Format the time to include milliseconds
    $milliseconds = sprintf("%06d", ($microtime - floor($microtime)) * 1000000);
    $date = new DateTime(date($format.'.' . $milliseconds, $microtime));

    // Output the formatted date with milliseconds
    return $date->format($format.".u");
}

function sanitizeS3Path($path) {
    if (is_null($path)) return null;
    // Remove leading/trailing slashes for consistency
    $path = trim($path, '/');
    // Normalize slashes
    $path = str_replace('\\', '/', $path);
    // Prevent directory traversal
    $path = preg_replace('/\.+\//', '', $path);
    return $path;
}

// PHP 8.4 introduces a new json_validate() function that does this exact same thing
// function json_validate($string) {
    // json_decode($string);
    // return (json_last_error() == JSON_ERROR_NONE);
// }

?>