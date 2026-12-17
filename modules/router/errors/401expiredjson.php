<?php
    // The same error body as an AppResponse failure: {message, code}.
    // Router 3.3.0 dropped `success` and `msg`; branch on the HTTP status.
    echo json_encode([
        "message" => "Expired Token",
        "code" => "401"
    ]);
?>