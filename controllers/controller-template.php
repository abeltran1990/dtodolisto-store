<?php

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

class <<Controller>> {

    /**
     * Handlers return an AppResponse (modules/response.php). The router sends
     * ->data on success and ->error on failure, with ->code as the HTTP status.
     * Never set http_response_code() and return an array: the router would
     * answer 200.
     *
     * Route it in routes.php, and give a private route its routePolicy() entry
     * in controllers/authorization.php.
     */
    function getController() {
        global $connObj, $appAuth;

        // Private routes: the caller's id, or null for an API/BFF caller.
        // $userId = $appAuth->checkAuthentication();

        $data = json_decode(file_get_contents('php://input'), true);

        if (is_array($data)) {
            $input_data = $data;
        } else {
            $input_data = $_REQUEST;
        }

        $id = isset($input_data['id']) ? (int)$input_data['id'] : 0;
        if ($id <= 0) {
            return new AppResponse(false, ['message' => 'id is required', 'code' => 'INVALID_ID'], 400);
        }

        $result = [];

        // $sSQL = "SELECT reg_ID AS id
        //          FROM web_registrations
        //          WHERE reg_ID = ?";
        // $rows = $connObj->preparedQuery($sSQL, "i", [$id]);
        // foreach ($rows as $row) {
        //     $result[] = $row->id;
        // }

        return new AppResponse(true, $result);
    }

}

?>
