<?php
    // The same error body as an AppResponse failure: {message, code}.
    // Retry-After says how many seconds to wait (router 3.5.0, modules/attempts.php).
    echo json_encode([
        "message" => "Too many attempts. Try again later.",
        "code" => "429"
    ]);
?>
