<?php
// Version 1.0.0
//
// AppResponse - what a handler returns to the router: success flag, payload
// and HTTP status. Moved out of functions.php 2026-10-24 unchanged;
// functions.php still loads it.

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

class AppResponse {
    /**
     * @var bool Success response true/false
     */
    public $success;

    /**
     * @var object|null The payload for a successful response.
     */
    public $data = null;

    /**
     * @var object|null The payload for a failed response.
     */
    public $error = null;

    /**
     * @var int The HTTP status code for the response.
     */
    public $code;

    /**
     * AppResponse constructor.
     *
     * @param mixed $data The response data.
     * @param int $code The HTTP status code (defaults to 200).
     */
    public function __construct(bool $success, $payload = [], int $code = 200) {
        $this->success = $success;
        $this->code = $code;
        $this->{$success ? 'data' : 'error'} = (object) $payload;
    }
}
