<?php
// Version 4.0
//
// Bootstrap aligned with debrain-spaces, debrain-shorturl, debrain-media and
// debrain-quickapi (shared modules: modules/router, authentication,
// authorization, crypto, dpop, database, response, network, http - see
// modules/SHARED.md). A landing has no third-party SDK surface, so there is
// one CORS allowlist and no sdk/ special case.

/**
 * Production Error Reporting:
 * E_ALL - Report all PHP errors, warnings, and notices.
 * ini_set('display_errors', 0) - Prevent errors from being displayed to the user.
 * ini_set('log_errors', 1) - Log errors to a file specified in php.ini or the default server log.
 */
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

define("_CFG_APPTYPE", "LANDING");

session_start();
ob_start();

// Configuration is loaded FIRST because the CORS handling below reads
// _CFG_ALLOWED_ORIGINS from it.
require_once '../configuration.php'; //Main configuration file. After this, _CFG_BASEDIR constant is set

require_once _CFG_BASEDIR.'/functions.php';
require_once _CFG_BASEDIR.'/modules/crypto.php';
require_once _CFG_BASEDIR.'/modules/authentication.php';
require_once _CFG_BASEDIR.'/controllers/authorization.php'; // Also loads modules/authorization.php
// require_once _CFG_BASEDIR.'/cachedsettings.php'; // Add if cachedsettings are used
// Project-only modules go next to the shared ones in modules/ and are loaded here.

/* ------------------------------------------------------------------------
 * CORS
 *
 * One allowlist, _CFG_ALLOWED_ORIGINS, derived in configuration.php from
 * _CFG_BASE and never from the request Host. Shared with the BFF origin check
 * in Auth::originAllowed(), so the two cannot drift.
 * ---------------------------------------------------------------------- */
$_corsAllowed = isset($_SERVER['HTTP_ORIGIN'])
             && in_array($_SERVER['HTTP_ORIGIN'], Auth::allowedOrigins(), true);

if ($_corsAllowed) {
    header("Access-Control-Allow-Origin: {$_SERVER['HTTP_ORIGIN']}");
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Max-Age: 86400'); // cache for 1 day
    header('Vary: Origin');
    // The SPA reads Bearer-Token off responses to pick up a token the server
    // rotated mid-session. Without this it is invisible to script.
    header('Access-Control-Expose-Headers: Bearer-Token');
}

// Preflight. Methods and headers are advertised only to an origin that
// cleared the allowlist.
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    if ($_corsAllowed) {
        header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
        // X-BFF-Token has to be advertised here or the browser strips it from
        // cross-origin calls to restricted routes. DPoP for API-key callers
        // working from a browser.
        header("Access-Control-Allow-Headers: Content-Type, Authorization, Authorization-Refresh, X-BFF-Token, DPoP, X-Requested-With, Accept, Origin");
    }
    exit(0);
}

// If a DB is NOT used, this could be turned off
$connObj = new Database($_DBCredentials);
$connObj->setLongLived(true);

// Authentication - establishes WHO is calling.
$auth = new Auth();
$auth->sso = true;                 // Users sign in via the SSO. Set to false for an app with its own login
// The router authenticates once the route is matched (Auth::authenticateRoute(),
// router 3.5.0), which is how auth/logout and token-exchange skip the refresh bootstrap.
$auth->sources = Auth::SOURCES_ALL; // Authorization header, then cookie, then X-BFF-Token

// Authorization - decides what that caller may reach.
$appAuth = new AppAuthorization();

require_once _CFG_BASEDIR.'/modules/router/router.php';
require_once _CFG_BASEDIR.'/routes.php';

// 'none' is the fallback for a class with no 'type' of its own, and for the
// 404 of a request that matches no route.
$router = new Router($routes, _CFG_BASEDIR, 'none');
$router->auth  = $auth;
// DO NOT OMIT. Without it the router falls back to a degraded path that
// cannot check BFF bindings and refuses every restricted route.
$router->authz = $appAuth;
// $router->debug = true; // Uncomment this line to enable router debugging

return $router->go();
