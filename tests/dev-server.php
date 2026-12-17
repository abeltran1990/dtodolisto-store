<?php
// Router script for PHP's built-in server, so the app can be tried at the ROOT of a host (where / is the
// storefront, /administrativo the CMS and /api the API) without an Apache virtual host:
//
//   php -S localhost:8770 -t public tests/dev-server.php      (run from the source/ folder)
//
// An existing file in public/ is served as is (the job .htaccess does under Apache); every other request
// goes to index.php. Development only.
$_path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$_file = __DIR__ . '/../public' . $_path;
if ($_path !== '/' && is_file($_file) && !preg_match('/\.php$/', $_file)) {
    return false;
}
chdir(__DIR__ . '/../public');
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/../public/index.php';
require __DIR__ . '/../public/index.php';
