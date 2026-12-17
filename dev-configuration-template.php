<?php
// Version 3.0.0 - shared modules: _ENV_/_CFG_ names, token lifetimes, DPoP, origins, health

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

// ---------------------------------------------------------------------------
// NAMING CONVENTION
//
//   _ENV_<VAR>  Bridge to an environment variable: the value is read with
//               getenv('<VAR>') and the suffix is EXACTLY that variable's
//               name, so searching for one finds the other. Secrets live
//               here. Never echo, log or return an _ENV_ constant.
//   _CFG_<NAME> A setting whose value lives in this file and guides how the
//               application behaves.
//
// Classified by SOURCE, not sensitivity: when a setting moves into the
// environment, it is renamed from _CFG_ to _ENV_ and the rename shows it.
// The pre-3.0 names (_CFG_JWT_KEY, _CFG_SSO_APPID, HOST, PROTECTED_IP_WHITELIST,
// ...) are gone.
// ---------------------------------------------------------------------------

// Default timezone, mainly used for DB operations
date_default_timezone_set('UTC');

// App configuration settings
define("_CFG_BASE", "http://debrain-[subdomain].localhost/");
define("_CFG_NAME", "[campaign]"); // Name of the Widget
define("_CFG_DEBUGRESPONSIVE", false); // Flag to show screen resolution during debugging
define("_CFG_ENVIRONMENT", "development"); // development, staging, uat, production
define("_CFG_BASEDIR", "[path][folder]\\source");  // Base folder where the code is located

// Database settings
define("_ENV_DB_HOST", getenv('DB_HOST'));
define("_ENV_DB_PORT", getenv('DB_PORT'));
define("_ENV_DB_USER", getenv('DB_USER'));
define("_ENV_DB_PASS", getenv('DB_PASS'));
define("_ENV_DB_NAME", getenv('DB_NAME'));

$_DBCredentials = new stdClass();
$_DBCredentials->servername = _ENV_DB_HOST;
$_DBCredentials->port = _ENV_DB_PORT;
$_DBCredentials->username = _ENV_DB_USER;
$_DBCredentials->password = _ENV_DB_PASS;
$_DBCredentials->dbname = _ENV_DB_NAME;

// Token settings
define("_ENV_JWT_APP", getenv('JWT_APP'));
// The SSO's key: verifies SSO-minted tokens only.
define("_ENV_JWT_KEY", getenv('JWT_KEY'));
// Signs and verifies the tokens THIS system mints - api and bff (and local).
// At least 64 characters and different from JWT_KEY, or those tokens can be
// neither issued nor accepted (Auth::signingKeyFor). Generate with:
//     php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
define("_ENV_JWT_LOCAL_KEY", getenv('JWT_LOCAL_KEY'));

// SSO settings
define("_ENV_SSO_APPID", getenv('SSO_APPID'));
define("_ENV_SSO_SECRET", getenv('SSO_SECRET'));
define("_CFG_SSO_LOGIN_URL", "https://sso.debrain.cloud/auth");
define("_CFG_SSO_EXCHANGE_TOKEN_URL", "https://api.sso.debrain.cloud/tokenexchange/v2");
define("_CFG_SSO_REFRESH_TOKEN_URL", "https://api.sso.debrain.cloud/refreshToken/v2");

// SSO refresh-token revocation on logout. OFF until the SSO has the endpoint:
// empty string = logout only clears this browser's cookie. When set,
// Auth::revokeAtSso() sends, on every POST auth/logout:
//     POST <url>   {"applicationId": "<SSO_APPID>", "refreshToken": "<token>"}
// See debrain-spaces configuration-template.php for the SSO-side checklist.
define("_CFG_SSO_REVOKE_TOKEN_URL", "");

// ---------------------------------------------------------------------------
// Token lifetimes - one place, on purpose. strtotime-style strings, validated
// by Auth::validateDuration(). NOT set here: SSO access and refresh token
// lifetimes, which the SSO decides.
// ---------------------------------------------------------------------------
define("_CFG_TOKEN_API_DURATION", "+60 minutes");   // when an API key has no apk_Duration
define("_CFG_TOKEN_BFF_DURATION", "+120 minutes");  // BFF token, reissued per page render

// NOT the refresh token's lifetime - the SSO decides that. This is how long
// this app retains the cookie.
define("_CFG_TOKEN_REFRESH_COOKIE_LIFETIME", "+30 days");
define("_CFG_TOKEN_REFRESH_THRESHOLD", 0.25);      // refresh in the final quarter of the token's life

// Cookie namespace. MUST be unique per project, or two apps on sibling
// subdomains overwrite each other's sessions. In use: debrain-spaces "spc_",
// debrain-shorturl "sc_", debrain-media "med_".
define("_CFG_COOKIE_PREFIX", "[prefix]_");

// DPoP (RFC 9449) - binds `api` tokens to a key the client holds. See
// modules/dpop.php. Needs sec_dpop_proofs (db/schema.sql).
//
// Token types that MUST be DPoP-bound. Callers using AuthAPICall()
// (modules/http.php) send proofs already. Do NOT list 'sso' until the SSO
// mints bound tokens (see the checklist in debrain-spaces
// configuration-template.php).
define("_CFG_DPOP_REQUIRED_TYPES", ['api']);
// Seconds a DPoP proof stays acceptable after its iat.
define("_CFG_DPOP_PROOF_MAX_AGE", 120);

// Private routes must have a routePolicy() entry (controllers/authorization.php).
// true:  a private route with no entry is refused (403, and logged) - forgetting
//        the entry closes the route.
// false: a private route with no entry is open to every privileged token type
//        (sso, api, local).
define("_CFG_PRIVATE_ROUTES_REQUIRE_POLICY", true);

// ---------------------------------------------------------------------------
// Origins permitted to make credentialed calls to THIS app.
//
// One allowlist, shared by the CORS headers in public/index.php and the BFF
// origin check in Auth::originAllowed(). Derived from _CFG_BASE and never from
// the request Host - a spoofed Host would otherwise produce an origin that
// matches itself.
//
// ONLY FOR BROWSER -> BACKEND CALLS. A server (a cron job, curl, another app)
// ignores CORS and never needs to be listed; it authenticates with an API-key
// token (apikey/token). Every origin listed here is FULLY TRUSTED: responses
// carry Access-Control-Allow-Credentials.
// ---------------------------------------------------------------------------
$_originParts    = parse_url(rtrim(_CFG_BASE, '/'));
$_allowedOrigins = [];
if (!empty($_originParts['scheme']) && !empty($_originParts['host'])) {
    $_allowedOrigins[] = $_originParts['scheme'] . '://' . $_originParts['host']
                       . (isset($_originParts['port']) ? ':' . $_originParts['port'] : '');
}
if (_CFG_ENVIRONMENT == 'development') {
    // Development only - these must never be allowed to call a deployed environment.
    $_allowedOrigins = array_merge($_allowedOrigins, [
        'http://localhost', 'http://localhost:5173', 'http://127.0.0.1', 'http://127.0.0.1:5173',
    ]);
}
define('_CFG_ALLOWED_ORIGINS', array_values(array_unique($_allowedOrigins)));
unset($_originParts, $_allowedOrigins);

// Reverse proxies / load balancers that sit in front of this app, as CIDR
// ranges or bare addresses. X-Forwarded-For is honoured ONLY when the request
// arrives from one of these - see getIp() in modules/network.php. Leave EMPTY
// when PHP is reached directly: the header is then ignored entirely, which is
// what stops a client from claiming an allowlisted IP.
define('_CFG_TRUSTED_PROXIES', [
    // '10.0.0.0/8',      // Example: a load balancer on the private network
]);

// IP allowlist for protected routes (CIDR-aware)
define('_CFG_ALLOWED_PROTECTED_IPS', [
    '127.0.0.1', // IPv4 localhost
    '::1',       // IPv6 localhost
    // '192.168.1.100', // Example: another server on the local network
    // '203.0.113.42',  // Example: a specific external service IP
]);

// Email settings
define("_ENV_HERMES_API_KEY", getenv('HERMES_API_KEY'));
define("_ENV_HERMES_API_SECRET", getenv('HERMES_API_SECRET'));

// Slack notification settings
define("_ENV_SLACK_IR_URL", getenv('SLACK_IR_URL'));
define("_ENV_SLACK_NOTIFICATION_URL", getenv('SLACK_NOTIFICATION_URL'));

define("_ENV_AES_KEY", getenv('AES_KEY')); // AES encryption key

// Storefront password gate for UAT / pre-launch reviews (routes.php, $_storefrontGate). Set the environment
// variable STOREFRONT_GATE_PASSWORD (vhost SetEnv) to put a password form in front of the customer storefront
// page and its API; leave it unset or empty for no gate. At least one non-digit character. The CMS has its
// own sign-in and is not gated.
define("_ENV_STOREFRONT_GATE_PASSWORD", (string) getenv('STOREFRONT_GATE_PASSWORD'));

// Health check (modules/health.php): PHP extensions this app needs beyond
// mysqli, openssl, curl and json; folders under _CFG_BASEDIR it writes to
// beyond db; free disk space below which it warns.
define("_CFG_HEALTH_EXTENSIONS", ['mbstring']);
define("_CFG_HEALTH_WRITABLE", []);
// define("_CFG_HEALTH_MIN_FREE_MB", 1024);

// Custom settings for this Landing Page

?>
