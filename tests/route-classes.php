<?php
/**
 * Route classes and route policies, without a database or a web server.
 *
 *   php tests/route-classes.php
 *
 * Ported from debrain-shorturl/source/tests/route-classes.php and cut down to
 * the classes the template uses (public, protected, private). Checks that:
 *   - each route lands in the class it is declared in;
 *   - every private route has a routePolicy() entry and every entry is a
 *     declared route (_CFG_PRIVATE_ROUTES_REQUIRE_POLICY refuses the rest);
 *   - the key the router passes to the gate indexes the policy;
 *   - the gate admits/refuses each audience as intended;
 *   - the route class map is validated (Router 3).
 */

error_reporting(E_ALL);
ini_set('display_errors', 1);

define('_CFG_APPTYPE', 'TEST');
$BASE = str_replace('\\', '/', dirname(__DIR__)); // the source root, wherever this is checked out
define('_CFG_BASEDIR', $BASE);
define('_CFG_BASE', 'http://landing.test/');
define('_CFG_ENVIRONMENT', 'production');
define('_CFG_PRIVATE_ROUTES_REQUIRE_POLICY', true);
define('_ENV_JWT_APP', 'route-test');
define('_ENV_JWT_KEY', 'route-test-key');
define('_ENV_SSO_APPID', 'route-test-app');

$_SERVER['REQUEST_URI'] = '/';
$_SERVER['HTTP_HOST']   = 'landing.test';
$_SERVER['PHP_SELF']    = '/index.php';
$_SERVER['SERVER_PORT'] = '80';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

chdir($BASE);
require_once $BASE . '/functions.php';
require_once $BASE . '/modules/router/router.php';
require_once $BASE . '/modules/authentication.php';
require_once $BASE . '/controllers/authorization.php';
require_once $BASE . '/routes.php';

$router = new Router($routes, $BASE, 'none');

$ref  = new ReflectionClass('Router');
$find = $ref->getMethod('findRoute');

/** Run the same most-restrictive-first cascade go() runs. */
function classify($router, $find, $method, $path) {
    $router->urlParts  = $path === '' ? [] : explode('/', $path);
    $router->partCount = count($router->urlParts);
    $url = $router->url; $url['method'] = $method; $router->url = $url;

    foreach (Router::ROUTE_CLASSES as $class) {
        $router->routeFound = false;
        $find->invoke($router, $router->routesFor($class));
        if ($router->routeFound) { return [$class, $router->routeMatch]; }
    }
    return ['unmatched', ''];
}

/** e.g. POST::apikey/revoke -> [POST, apikey/revoke]; a :param becomes 42 */
function concrete($key, $value = '42') {
    $parts  = explode('::', $key);
    $method = count($parts) === 2 ? $parts[0] : 'GET';
    $path   = count($parts) === 2 ? $parts[1] : $parts[0];
    $path   = implode('/', array_map(function ($s) use ($value) {
        return ($s !== '' && $s[0] === ':') ? $value : $s;
    }, explode('/', $path)));
    return [$method, $path];
}

foreach (Router::ROUTE_CLASSES as $class) {
    ${$class . '_routes'} = $router->routesFor($class);
}

$pass = 0; $fail = 0;
function ok($label, $cond, $detail = '') {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$label}\n"; }
    else { $fail++; echo "  FAIL  {$label} -- {$detail}\n"; }
}


/* ======================================================================== */
echo "== Route classification ==\n";

$expect = [
    // The credential exchange and session plumbing stay public.
    ['POST', 'apikey/token',          'public'],
    ['GET',  'token-exchange',        'public'],
    ['POST', 'token-refresh',         'public'],
    ['POST', 'auth/logout',           'public'],
    ['GET',  'test',                  'public'],
    ['GET',  'instructions',          'public'],

    // Pages and the app API (storefront at /, CMS at /administrativo, JSON under /api).
    ['GET',  '',                           'public'],
    ['GET',  'administrativo',             'public'],
    ['GET',  'administrativo/pedidos/12',  'public'],
    ['GET',  'api/storefront/bootstrap',   'public'],
    ['POST', 'api/cms/auth/login',         'public'],
    ['POST', 'api/cms/auth/verify-device', 'public'],
    ['GET',  'api/cms/devices/pending',    'private'],
    ['POST', 'api/cms/users/5/reset-secret', 'private'],
    ['GET',  'api/cms/bootstrap',          'private'],
    ['GET',  'tienda',                     'unmatched'],
    ['GET',  'storefront/bootstrap',       'unmatched'],
    ['GET',  'cms/bootstrap',              'unmatched'],

    // IP-only operator utilities.
    ['GET',  'apikey/key',            'protected'],
    ['POST', 'apikey/check-token',    'protected'],
    ['GET',  'admin/backup-schema',   'protected'],
    ['GET',  'admin/migrations',      'protected'],
    ['POST', 'admin/migrations',      'protected'],
    ['POST', 'admin/migrations/baseline/x.sql', 'protected'],
    ['GET',  'admin/health',          'protected'],

    // Identity and API-key management need a token.
    ['GET',  'auth/me',               'private'],
    ['GET',  'auth/roles',            'private'],
    ['POST', 'apikey/add',            'private'],
    ['POST', 'apikey/reset',          'private'],
    ['POST', 'apikey/revoke',         'private'],

    // Method-pinned: the wrong method matches nothing.
    ['GET',  'apikey/token',          'unmatched'],
    ['GET',  'apikey/add',            'unmatched'],
    ['POST', 'admin/health',          'unmatched'],
];
foreach ($expect as $case) {
    list($method, $path, $want) = $case;
    list($got, $match) = classify($router, $find, $method, $path);
    ok(sprintf('%-5s %-32s -> %s', $method, $path === '' ? "''" : $path, $want), $got === $want,
       "got '{$got}'" . ($match ? " via '{$match}'" : ''));
}

/* ======================================================================== */
echo "\n== Every private route has a policy, every policy a route ==\n";

$policyMethod = new ReflectionMethod('AppAuthorization', 'routePolicy');
$policy = $policyMethod->invoke(new AppAuthorization());

$missing = array_values(array_diff(array_keys($private_routes), array_keys($policy)));
ok('every private route has a routePolicy() entry', empty($missing),
   'refused at the gate for want of a policy: ' . implode(', ', $missing));

$orphans = array_values(array_diff(array_keys($policy), array_keys($private_routes)));
ok('every routePolicy() key is a declared private route', empty($orphans),
   'rules that can never apply: ' . implode(', ', $orphans));

foreach (array_keys($policy) as $key) {
    list($method, $path) = concrete($key);
    classify($router, $find, $method, $path);
    if ($router->routeKey !== $key) {
        ok("{$method} {$path} reaches the gate as '{$key}'", false, "router passed '{$router->routeKey}'");
    }
}
ok('every policy key is what the router passes to the gate', true);

/* ======================================================================== */
echo "\n== Gate decisions per audience ==\n";

/** The gate, minus the session-store lookup (no database here). */
class TestAuthorization extends AppAuthorization {
    protected function tokenIsRevoked() { return false; }
}

/** A validated token of $type carrying $roles. */
function caller($type, array $roles = []) {
    $a = (new ReflectionClass('Auth'))->newInstanceWithoutConstructor();
    $a->type         = $type;
    $a->access_token = 'test';
    $a->valid        = true;
    $a->expired      = false;
    $a->dpop_error   = null;
    $a->roles        = array_map(fn($r) => (object)['name' => $r], $roles);
    $a->userId       = $type === Auth::TYPE_SSO ? 'sso-user-1' : null;
    $a->userIdResolved = true;
    return $a;
}

function gate($type, $roles, $routeKey) {
    global $auth;
    $auth = caller($type, $roles);
    return (new TestAuthorization())->authorizeRoute('private', $routeKey)->allowed;
}

$cases = [
    // [type, roles, route, allowed?]
    [Auth::TYPE_SSO, ['general'],    'GET::auth/me',         true],
    [Auth::TYPE_API, [],             'GET::auth/me',         true],
    [Auth::TYPE_BFF, [],             'GET::auth/me',         false], // not privileged
    [Auth::TYPE_SSO, ['general'],    'POST::apikey/add',     false],
    [Auth::TYPE_SSO, ['admin'],      'POST::apikey/add',     false],
    [Auth::TYPE_SSO, ['superadmin'], 'POST::apikey/add',     true],
    [Auth::TYPE_API, [],             'POST::apikey/add',     false], // an integration cannot mint keys
    [Auth::TYPE_SSO, ['superadmin'], 'POST::apikey/revoke',  true],
    [Auth::TYPE_SSO, ['superadmin'], 'GET::no/such/route',   false], // no policy -> refused
];
foreach ($cases as $c) {
    list($type, $roles, $route, $want) = $c;
    $got = gate($type, $roles, $route);
    ok(sprintf('%-4s %-12s %-24s %s', $type, implode(',', $roles) ?: '-', $route, $want ? 'allowed' : 'refused'),
       $got === $want, $got ? 'was allowed' : 'was refused');
}

/* ======================================================================== */
echo "\n== ownerScope() fails closed ==\n";

$auth = caller(Auth::TYPE_API);
$scope = (new TestAuthorization())->ownerScope('ent_Owner');
ok('no user id and not superadmin matches nothing', trim($scope->sql) === 'AND 1 = 0', "sql was '{$scope->sql}'");

$auth = caller(Auth::TYPE_SSO, ['general']);
$scope = (new TestAuthorization())->ownerScope('web_entries.ent_Owner');
ok('a user is scoped to their own rows', $scope->sql === ' AND web_entries.ent_Owner = ?' && $scope->params === ['sso-user-1']);

$auth = caller(Auth::TYPE_SSO, ['superadmin']);
$scope = (new TestAuthorization())->ownerScope('ent_Owner');
ok('a superadmin is not scoped', $scope->sql === '');

$threw = false;
try { (new TestAuthorization())->ownerScopeFor('no-such-entity'); } catch (Exception $e) { $threw = true; }
ok('an unknown owner entity is refused', $threw);

/* ======================================================================== */
echo "\n== Route class map ==\n";

$rejects = function ($routes) use ($BASE) {
    try { new Router($routes, $BASE, 'none'); return false; }
    catch (InvalidArgumentException $e) { return $e->getMessage(); }
};
ok('a misspelt class is refused', (bool)$rejects(['privte' => ['routes' => []]]));
ok('the 2.x flat route list is refused', (bool)$rejects(['POST::apikey/token' => 'x']));
ok('an unknown response type is refused', (bool)$rejects(['public' => ['type' => 'xml', 'routes' => []]]));

$untyped = [];
foreach ($router->routeClasses as $class => $def) {
    if ($def['type'] === null) { $untyped[] = $class; }
}
ok('every class in routes.php declares its response type', empty($untyped), implode(', ', $untyped));

$effective = function ($class, $route) use ($router) {
    $dest = $router->routesFor($class)[$route];
    if (preg_match('/^(json|text|html|none|void)::/', $dest, $m)) { return $m[1]; }
    return $router->routeClasses[$class]['type'];
};
foreach ([['public',  'POST::apikey/token',      'text'],
          ['public',  'GET::token-exchange',     'none'],
          ['public',  'POST::token-refresh',     'json'],
          ['public',  'GET::test',               'none'],
          ['private', 'GET::auth/me',            'json']] as $c) {
    list($class, $route, $want) = $c;
    $got = $effective($class, $route);
    ok(sprintf('%-8s %-26s answers %s', $class, $route, $want), $got === $want, "got '{$got}'");
}

echo "\n" . str_repeat('-', 60) . "\nPASS {$pass}   FAIL {$fail}\n";
exit($fail === 0 ? 0 : 1);
