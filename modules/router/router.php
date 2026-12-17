<?php
// Version 3.5.0 - public classes may declare `gates` (a password in front of routes, gate.php) and `limits` (failed credential checks counted per caller, 429, modules/attempts.php); Auth runs after the route is matched (Auth::authenticateRoute()); 3.4.0 a last route part written :name* takes the rest of the URL; 3.3.1 Error-Log header strips \r/\n via escapes, not raw bytes (git read the file as binary); 3.3.0 JSON error pages send {message, code} only; 3.2.0 json/text routes answer 401 instead of redirecting to the SSO; 3.1.0 handler try/catch; 3.0.0 routes grouped by class

require_once __DIR__ . '/gate.php';
if (is_file(dirname(__DIR__) . '/attempts.php')) {
    require_once dirname(__DIR__) . '/attempts.php';
}

class Router {

    public $gates = [];      // Public route key => the password that opens it - see setRoutes() and gate.php
    public $limits = [];     // Public route key => [limit, window] (null: Attempts' defaults) - see setRoutes()
    public $gateForm = null; // What errors/gate.php shows - see answerGate()
    public $retryAfter = 0;  // Seconds a 429 asks the caller to wait
    public $basedir; // Base directory for all included destinations
    public $contentType; // Standard content type to be returned
    public $siteUrl; // base uri of website - Not used, use $this->url['host'].$this->url['host']
    public $url_protocol; // connection protocol ssl or ... - Not used, use $this->url['scheme']
    public $ip = null;
    public $request_uri = null;
    public $http_host = null;
    public $php_self = null;
    public $go_uri = null;
    public $page; // requested page
  	public $url; // Parsed URL
    public $routeClasses = []; // class => ['type' => ?string, 'routes' => [...]], in ROUTE_CLASSES order - see setRoutes()
    public $authz = null; // Authorization layer - decides who may reach what
    public $auth = null; // JWT used to authenticate and authorize endpoints
    public $appLog = null; // JWT used to authenticate and authorize endpoints
    public $routeprivacy = 'public'; // public if only public routes should be checked, private if both public and privaye routes should be checked
    public $routecase = 'strict'; // strict route case means route parts and calls must match exactly (ucase an lowercase), 'loose' means case differences don't matter
    public $authorized = false; // Flag to indicate if the call has been authorized
    public $routeFound = false; // Flag to indicate if a matching route has been found
    public $routeMatch = ''; // Matching route - the PATH pattern, method stripped
    public $routeKey = ''; // Matching route exactly as keyed in routes.php, e.g. 'GET::auth/me'
    public $destMatch = ''; // Matching destination
    public $partCount = 0; // Number of parts that make of the route
    public $urlParts = []; // Parts that make of the route
    public $partsMatch = false; // Flag to indicate if all parts match
    public $hasParams = false;  // Flag to indicate if the call has parameters
    public $params = [];    // Array of params in route
    public $paramValues = []; // Array of values passed with the route
    public $redirected = false; // Flag to indicate if this call is a redirect, to prevent infinite loops
    public $responseCode = 200;
    public $debug = false; // Turns debug headers on or off

    /**
     * Route classes, in the order go() tries them. The first class holding a
     * matching route governs the request, so a path declared in two classes
     * gets the stricter gate - wherever it is written in routes.php.
     *
     * `application` and `sdk` sit above `protected` even though neither is
     * "stricter" in a way the other can be ranked against - one demands a
     * credential, the other a source IP. What decides the order is which
     * mistake is worse if a path is ever listed in both: matching the
     * credential class first means such a path demands the credential, and the
     * IP allowlist becomes an unused belt rather than a bypass.
     */
    const ROUTE_CLASSES = ['private', 'restricted', 'application', 'sdk', 'protected', 'public'];

    // Response types a class may declare as its default.
    const CONTENT_TYPES = ['json', 'text', 'html', 'none', 'void'];

    /**
     * @param array  $routes  Route classes - see setRoutes()
     * @param string $basedir Base directory for every destination script
     * @param string $type    Router-wide default response type: used by a
     *                        class that declares no 'type', and for a request
     *                        that matches no route at all (the 404)
     */
    public function __construct( $routes = [], $basedir = '', $type = 'void' ) {

        // Sets the base directory, making sure it ends in a /
        $this->basedir = rtrim($basedir,"/")."/";

        // Standard content type to be returned - json or html
        $this->contentType = $type;

        $this->setRoutes($routes);

        // error_log("Request URI:".$_SERVER['REQUEST_URI']);
        // error_log("Server Name:".$_SERVER['SERVER_NAME']);
        // error_log("Host:".$_SERVER['HTTP_HOST']);
        // error_log("Self:".$_SERVER['PHP_SELF']);

        $this->request_uri = $_SERVER['REQUEST_URI'];
        $this->http_host = $_SERVER['HTTP_HOST'];
        $this->php_self = $_SERVER['PHP_SELF'];

        $this->ip = getIP();

        if (substr( $this->request_uri, -2 ) === '//') { // Adds a [-void-] to stand in for an empty value at the end
            $fullUrl = substr( $this->request_uri, 0, -1 ).'[-void-]';
        } else {
            $fullUrl = $this->request_uri;
        }
        if (substr( $fullUrl, 0, 2 ) === '//') { // Adds a [-void-] to stand in for an empty value at the beggining
            $fullUrl = '/[-void-]/'.substr( $fullUrl, 2 );
        }
        // error_log("FullUrl:".$fullUrl);

        $base = $this->php_self;
        $indexpos = strpos( $base, '/index.php' );
        if ($indexpos === false) { // The index.php handling the request was not found, this is probably an error
            error_log("Bad Index positioning");
            error_log("URI:".$this->request_uri);
            error_log($_SERVER['PHP_SELF']);
        } else { // Otherwise, the /index.php is removed from the name of the handling script to come up with the base folder for the call
            $base = substr( $base, 0, $indexpos );
        }
        // error_log("Base:".$base);

        $this->url = parse_url($fullUrl);
        // A lot of the URL parts are not always set, so they must be set manually
        if (isset($this->url["path"])) {
            $this->url["port"] = $_SERVER['SERVER_PORT'];
        } else {
            $this->url["path"] = '/';
            $this->url["port"] = null;
        }
        $this->url["method"] = $_SERVER['REQUEST_METHOD'];
        $this->url["scheme"] = 'http://';

        // protocol recognizer http or ssl
        if ( @$_SERVER['HTTPS'] == 'on' || @$_SERVER['SERVER_PORT'] == 443 ) {
            $this->url["scheme"] = 'https://';
        }
        $this->url["host"] = $this->http_host;
        $this->url["base"] = $base;

        // Sets the URL Query Parameters as a Super Global. Used by SSO
        if (isset($this->url['query'])) {
            parse_str($this->url['query'], $urlQueryParams);
            if ($urlQueryParams) {
                $GLOBALS['urlQueryParameters'] = $urlQueryParams;
            } else {
                $GLOBALS['urlQueryParameters'] = [];
            }
        } else {
            $this->url['query'] = null;
        }

        $this->page = $this->request_uri;
        // error_log("Page1:".$this->page);
        // error_log("Path1:".$this->url["path"]);

        if ($base) {
            if (substr( $this->url["path"], 0, strlen($base) ) === $base) { // Erases any leading instances of the base
                $this->url["path"] = substr( $this->url["path"], strlen($base));
            }
            if (substr( $this->page, 0, strlen($base) ) === $base) { // Erases any leading instances of the base
                $this->page = substr( $this->page, strlen($base));
            }
        }
        if (substr( $this->url["path"], -1 ) === '/') { // Erases the last trailing /
            $this->url["path"] = substr( $this->url["path"], 0, -1 );
        }
        if (substr( $this->url["path"], 0, 1 ) === '/') { // Erases any initial leading /
            $this->url["path"] = substr( $this->url["path"], 1);
        }
        // error_log("Page:".$this->page);
        // error_log("Path:".$this->url["path"]);

        /*
                ["scheme"]=>
                ["host"]=>
                ["port"]=>
                ["user"]=>
                ["pass"]=>
                ["base"]=>
                ["path"]=>
                ["query"]=>
                ["fragment"]=>
        */

    }

    /**
     * Sets the routes, grouped by class:
     *
     *   [
     *     'public'  => ['type' => 'json', 'routes' => ['POST::apikey/token' => '...']],
     *     'private' => ['type' => 'json', 'routes' => [...]],
     *   ]
     *
     * Every class is optional. 'type' is optional; when given it is the
     * class's default response type, and a destination prefix ('text::...')
     * still overrides it for one route.
     *
     * Since 3.5.0 the PUBLIC class may also declare (every key a route of its
     * own 'routes'):
     *
     *   'gates'  => ['<password>' => ['GET::instructions', ...]]
     *               The routes answer a password form until the browser has
     *               entered the password (gate.php). Wrong passwords count as
     *               failed attempts, like 'limits'.
     *   'limits' => ['POST::apikey/token', 'POST::auth/login' => [5, 900]]
     *               Routes that check credentials: each 401 they answer is a
     *               failed attempt of this caller (modules/attempts.php), and
     *               a caller with too many is answered 429 without running
     *               the handler. [failures, seconds]; a bare key takes the
     *               defaults (10 per 15 minutes, _CFG_ATTEMPTS_*).
     *
     * Only the public class: every other class already demands a credential
     * the router checks, and its 401s (an expired token) are routine.
     *
     * A malformed map throws rather than routing around the mistake: a typo in
     * a class name ('privte') would otherwise leave every route in it
     * unreachable, or - for a class that is checked BEFORE a looser one -
     * quietly let the looser class's twin of a route answer instead.
     *
     * Replaces the 2.x positional signature
     * (public, private, protected, basedir, type, restricted, application, sdk),
     * whose argument order matched neither the matching order nor anything else.
     *
     * @param  array $routes
     * @throws InvalidArgumentException
     */
    public function setRoutes($routes) {
        if (!is_array($routes)) {
            throw new InvalidArgumentException('Router: routes must be an array of route classes');
        }

        $unknown = array_diff(array_keys($routes), self::ROUTE_CLASSES);
        if ($unknown) {
            throw new InvalidArgumentException("Router: unknown route class '" . implode("', '", $unknown) . "'"
                . " - expected one of " . implode(', ', self::ROUTE_CLASSES)
                . " (Router 3 takes ['<class>' => ['type' => ..., 'routes' => [...]]])");
        }

        $this->routeClasses = [];
        $this->gates  = [];
        $this->limits = [];
        foreach (self::ROUTE_CLASSES as $class) {
            if (!isset($routes[$class])) {
                continue;
            }
            $def = $routes[$class];

            if (!is_array($def) || !isset($def['routes']) || !is_array($def['routes'])) {
                throw new InvalidArgumentException("Router: route class '{$class}' needs a 'routes' array");
            }
            $allowed = $class === 'public' ? ['type', 'routes', 'gates', 'limits'] : ['type', 'routes'];
            $extra = array_diff(array_keys($def), $allowed);
            if ($extra) {
                throw new InvalidArgumentException("Router: route class '{$class}' has unknown key '" . implode("', '", $extra) . "'"
                    . (array_intersect($extra, ['gates', 'limits']) ? " - gates and limits belong to the public class only" : ''));
            }
            $type = isset($def['type']) ? $def['type'] : null;
            if ($type !== null && !in_array($type, self::CONTENT_TYPES, true)) {
                throw new InvalidArgumentException("Router: route class '{$class}' has unknown type '{$type}'");
            }

            $this->routeClasses[$class] = ['type' => $type, 'routes' => $def['routes']];

            if ($class === 'public') {
                $this->setGates($def['gates'] ?? [], $def['routes']);
                $this->setLimits($def['limits'] ?? [], $def['routes']);
            }
        }
    }

    /** 'gates' => ['<password>' => [route keys]], kept as route key => password. */
    private function setGates($gates, $routes) {
        if (!is_array($gates)) {
            throw new InvalidArgumentException("Router: 'gates' must be an array of password => route keys");
        }
        foreach ($gates as $password => $keys) {
            if (!is_string($password) || $password === '' || !is_array($keys)) {
                throw new InvalidArgumentException("Router: each gate is a password => a list of route keys");
            }
            foreach ($keys as $key) {
                if (!isset($routes[$key])) {
                    throw new InvalidArgumentException("Router: gated route '{$key}' is not a public route");
                }
                if (isset($this->gates[$key])) {
                    throw new InvalidArgumentException("Router: route '{$key}' is in two gates");
                }
                $this->gates[$key] = $password;
            }
        }
    }

    /** 'limits' => [route key, or route key => [failures, seconds]], kept as route key => [limit, window]. */
    private function setLimits($limits, $routes) {
        if (!is_array($limits)) {
            throw new InvalidArgumentException("Router: 'limits' must be an array of route keys");
        }
        foreach ($limits as $key => $value) {
            if (is_int($key)) {
                list($key, $value) = [$value, [null, null]];
            }
            if (!is_string($key) || !isset($routes[$key])) {
                throw new InvalidArgumentException("Router: limited route '{$key}' is not a public route");
            }
            if (!is_array($value) || count($value) !== 2) {
                throw new InvalidArgumentException("Router: the limit of '{$key}' must be [failures, seconds]");
            }
            $this->limits[$key] = array_values($value);
        }
    }

    /**
     * The routes declared in one class; empty for a class that was left out.
     *
     * @param  string $class One of ROUTE_CLASSES
     * @return array
     */
    public function routesFor($class) {
        return isset($this->routeClasses[$class]) ? $this->routeClasses[$class]['routes'] : [];
    }

    /**
     * The matched route's parameters by name, colon stripped:
     * 'sdk/:appID/upload/initiate' called as sdk/abc/... gives ['appID' => 'abc'].
     *
     * @return array
     */
    public function routeParams() {
        $out = [];
        foreach ($this->params as $i => $name) {
            $out[ltrim((string)$name, ':')] = isset($this->paramValues[$i]) ? $this->paramValues[$i] : null;
        }
        return $out;
    }

    /**
     * Ask the authorization layer whether this caller may reach this route.
     *
     * The router does not decide access itself - it classifies the route and
     * delegates. $this->authz is an Authorization instance supplied by the
     * application (see public/index.php).
     *
     * Falls back to the pre-authorization-layer behaviour when no layer is
     * wired, so this router still works in a project that has not adopted one:
     * a valid unexpired token clears a private route, and protected routes are
     * gated on the IP allowlist.
     *
     * @param  string $routeClass private|restricted|application|sdk|protected|public
     * @param  string $route      The matched route, keyed exactly as in routes.php
     *                            ('GET::auth/me') - see $routeKey
     * @return object {allowed, code, message, expired}
     */
    protected function authorize($routeClass, $route) {
        if ($this->authz && method_exists($this->authz, 'authorizeRoute')) {
            return $this->authz->authorizeRoute($routeClass, $route, $this->routeParams());
        }

        $verdict = function ($allowed, $code, $message, $expired = false) {
            return (object)['allowed' => $allowed, 'code' => $code, 'message' => $message, 'expired' => $expired];
        };

        // SDK routes are refused outright without an authorization layer: the
        // credentials they accept are per-app data that only the project's
        // layer can read. Checked before the token block below, because a
        // request here may legitimately carry no token at all.
        if ($routeClass == 'sdk') {
            return $verdict(false, 403, "SDK route {$route} requires an authorization layer; set \$router->authz");
        }

        if ($routeClass == 'protected') {
            $client_ip = getIP();
            // Same question the authorization layer asks (CIDR-aware), when it
            // is loaded; an exact match only for a project without it.
            $ipAllowed = (class_exists('Authorization') && method_exists('Authorization', 'ipIsAllowedForProtected'))
                ? Authorization::ipIsAllowedForProtected($client_ip)
                : (defined('_CFG_ALLOWED_PROTECTED_IPS') && in_array($client_ip, _CFG_ALLOWED_PROTECTED_IPS, true));
            if (!$ipAllowed) {
                return $verdict(false, 403, "IP {$client_ip} not allowed on protected route {$route}");
            }
            return $verdict(true, 200, '');
        }

        if (!isset($this->auth->access_token) || !$this->auth->access_token) {
            return $verdict(false, 401, "Route {$route} was called without authorization");
        }
        if (!$this->auth->valid) {
            return $verdict(false, 401, "Invalid JWT");
        }
        if ($this->auth->expired) {
            return $verdict(false, 401, "Expired JWT", true);
        }

        // Restricted routes are refused outright without an authorization layer.
        //
        // Their whole point is a token bound to a session and an origin, and
        // those bindings can only be checked by Auth::verifyBffBinding() via
        // the authorization layer. Half-enforcing them here - accepting the
        // token because it is signed, without proving it belongs to this
        // browser - would be worse than not offering the route class at all.
        if ($routeClass == 'restricted') {
            return $verdict(false, 403, "Restricted route {$route} requires an authorization layer; set \$router->authz");
        }

        // Application routes, likewise, and for the same reason rather than a
        // borrowed one. The type check is easy enough to repeat here, but an
        // app token's REVOCATION check is not: it needs the project's token
        // store, which is what the authorization layer supplies. Accepting a
        // signed app token here would accept one whose credential was rotated
        // an hour ago, which is precisely the case the class exists to stop.
        if ($routeClass == 'application') {
            return $verdict(false, 403, "Application route {$route} requires an authorization layer; set \$router->authz");
        }

        // TYPE GATE.
        //
        // This check used to be missing entirely: the fallback accepted any
        // signed, unexpired token, and a BFF token satisfies all of that. So a
        // project that copied this router but never assigned $router->authz got
        // no type enforcement at all, and a token any visitor can obtain from a
        // rendered page opened every private route.
        //
        // Kept in step with the authorization layer by asking Auth the same
        // question rather than repeating the list. The literals are only a
        // fallback for a project that has not adopted modules/authentication.php.
        if ($routeClass == 'private') {
            $type = isset($this->auth->type) ? $this->auth->type : null;

            $privileged = (class_exists('Auth') && defined('Auth::TYPES_PRIVILEGED'))
                ? Auth::TYPES_PRIVILEGED
                : ['sso', 'api', 'local'];

            if ($type === null || !in_array($type, $privileged, true)) {
                return $verdict(false, 403, "Token type '" . ($type ?: 'unknown') . "' cannot access private route {$route}");
            }
        }

        return $verdict(true, 200, '');
    }

    /**
     * Take the content type the MATCHED ROUTE declared, before its destination
     * is replaced by an error script.
     *
     * A destination looks like `json::controllers/spaces-app.php::SpacesApp->...`,
     * and the `json::` prefix is what sets $this->contentType - but that
     * parsing happens further down go(), operating on $this->destMatch. An
     * authorization failure overwrites destMatch with '401' or '403' BEFORE
     * then, so the prefix is gone by the time anything looks for it and
     * contentType is left at whatever the constructor was given ('none', from
     * public/index.php).
     *
     * The effect was that every 401 and 403 answered with errors/401.php - a
     * 22-byte text file reading "Unauthorized 401 error" - served as
     * text/html. errors/401json.php and errors/403json.php have existed all along
     * and were unreachable: nothing could ever set contentType to 'json' on a
     * failure path.
     *
     * That is survivable for a browser hitting a page route. It is not
     * survivable for an API: a client that asked for JSON, and whose error
     * handling parses JSON, gets a parse error instead of the reason it was
     * refused. The third-party app API is documented in
     * public/docs/openapi.yaml as returning a JSON body on every status, and
     * this is what makes that true.
     *
     * Since 3.0 a route class can declare a default type, which go() applies
     * as soon as the route matches - so this matters only for a route whose
     * prefix differs from its class's type.
     *
     * Only ever narrows nothing: a route that declared no prefix keeps the
     * current contentType, so a page route's error output is unchanged.
     */
    private function adoptDeclaredContentType() {
        $prefixes = [
            'json::' => 'json',
            'text::' => 'text',
            'html::' => 'html',
            'none::' => 'none',
            'void::' => 'none',
        ];

        foreach ($prefixes as $prefix => $type) {
            if (substr($this->destMatch, 0, strlen($prefix)) === $prefix) {
                $this->contentType = $type;
                return;
            }
        }
    }

    // run router
    /**
    * @param string $uri - If null, it will use the router requested via $_SERVER['REQUEST_URI'];
    * @param string $method - Default is GET
    */
    public function go($uri = null, $method = 'GET') {
        global $router, $auth, $appLog; // These objects are globalized so that the called function can use them

        $this->routeFound = false;
        $this->routeMatch = '';
        $this->routeKey = '';
        $this->destMatch = '';

        // If a URI is set, it will run the route with that uri, otherwise, it will use the URI requested when called
        if (!is_null($uri)) {

            $this->page = $uri;
            // error_log("goUri:".$uri);

            if (substr( $uri, 0, 2 ) === '//') { // Adds a [-void-] to stand in for an empty value at the beggining of the url
                $uri = '/[-void-]/'.substr( $uri, 2 );
            }
            $new_url = parse_url($uri);
            $this->url["path"] = $new_url["path"];
            $this->url["query"] = isset( $new_url["query"] ) ? $new_url["query"] : '';
            $this->url["method"] = $method;

            if (substr( $this->url["path"], -2 ) === '//') { // Adds a [-void-] to stand in for an empty value
                $this->url["path"] = substr( $this->url["path"], 0, -1 ).'[-void-]';
            } elseif (substr( $this->url["path"], -1 ) === '/') { // Erases the last trailing /
                $this->url["path"] = substr( $this->url["path"], 0, -1 );
            }
            if (substr( $this->url["path"], 0, 1 ) === '/') { // Erases any initial leading /
                $this->url["path"] = substr( $this->url["path"], 1);
            }

            // Any additional queries coming in through the function parameter must be added to the general URL request
            if ($this->url["query"]) {
                $newQueries = explode( '&', $this->url["query"] );
                foreach($newQueries as $query) {
                    $queryParts = explode( '=', $query );
                    $_GET[$queryParts[0]] = $queryParts[1];
                    $_REQUEST[$queryParts[0]] = $queryParts[1];
                }
            }
            // error_log("goPath:".$this->url["path"]);

        }

        // Creates a log entry
        if (isset($this->appLog->routes)) {
            if ($this->appLog->routes) {
                $appLog->insRouterLog( $this->ip, $this->request_uri, $this->http_host, $this->php_self, $this->url, $this->page );
            }
        }

        // Breaks the calling URL into parts
        if ($this->url["path"] == '') {
            $this->urlParts = [];
        } else {
            $this->urlParts = explode( '/', $this->url["path"] );
            $this->urlParts = str_replace( '[-void-]', '', $this->urlParts );
        }
        $this->partCount = count($this->urlParts);
        $callValues = [];
        $allParams = true;
        // error_log("Path Inside:".$this->url["path"]);
        // error_log("URL Parts:".json_encode($this->urlParts));

        // If a direct call to a 401 is made (go('401')), no routing is performed
        if (!is_null($uri) && ($uri == '401')) {
            $destScript = '401'; // Forces a 401 error
            $this->destMatch = '401';
            if ($this->debug) {
                header("Error-Log-Redirect: Direct 401");
            }

        // Otherwise the route is matched, classified, and the authorization
        // layer decides whether this caller may reach it.
        } else {

            // A gate's form posts back to the gated page's own URL, so the
            // POST is matched as the page's GET (see gate.php). Answered here,
            // whatever the outcome: the page itself is not run.
            if (is_null($uri) && $this->gates && RouterGate::isAttempt()) {
                $this->url['method'] = 'GET';
                $this->findRoute($this->routesFor('public'));
                $this->url['method'] = 'POST';
                if ($this->routeFound && isset($this->gates[$this->routeKey])) {
                    $this->tryGate($this->gates[$this->routeKey]);
                }
                $this->routeFound = false;
                $this->routeMatch = '';
                $this->routeKey = '';
                $this->destMatch = '';
            }

            // Strictest class first - see ROUTE_CLASSES. A request matching no
            // route stays 'public' and falls through to the 404.
            $this->routeprivacy = 'public';
            foreach ($this->routeClasses as $class => $def) {
                $this->findRoute($def['routes']);
                if ( $this->routeFound ) {
                    $this->routeprivacy = $class;
                    // The class's default; a destination prefix (json::,
                    // none::, ...) still overrides it further down.
                    if ($def['type'] !== null) {
                        $this->contentType = $def['type'];
                    }
                    break;
                }
            }

            // Authentication, now that the route is known (Auth 2.3.0): Auth
            // decides from the route key whether this request may bootstrap a
            // session from the refresh cookie. A project whose public/index.php
            // still authenticates by itself has not opted in, and Auth does
            // nothing here.
            if ($this->auth && method_exists($this->auth, 'authenticateRoute')) {
                $this->auth->authenticateRoute($this->routeKey);
            }

            // Gates and limits: public routes only (setRoutes()).
            if ($this->routeFound && $this->routeprivacy == 'public') {
                if (isset($this->gates[$this->routeKey]) && !RouterGate::unlocked($this->gates[$this->routeKey])) {
                    $wait = $this->attemptsBlocked($this->gateScope($this->gates[$this->routeKey]), [null, null]);
                    $this->answerGate($wait ? 429 : 401, '', $wait);
                }
                if (isset($this->limits[$this->routeKey])
                    && ($wait = $this->attemptsBlocked($this->routeKey, $this->limits[$this->routeKey]))) {
                    $this->adoptDeclaredContentType();
                    $this->retryAfter = $wait;
                    $destScript = '429';
                    $this->destMatch = '429';
                    error_log("Router: too many failed attempts on {$this->routeKey}");
                }
            }

            // The decision itself belongs to the project's policy, not to the
            // router. Previously this was inline here and consisted of "is the
            // token valid and unexpired" - with no check of the token's TYPE or
            // the caller's ROLE, so any valid token opened any private route.
            if ( $this->routeFound && ($this->routeprivacy != 'public') ) {

                // routeKey, NOT routeMatch. The policy layer keys its per-route
                // rules exactly as routes.php does ('GET::auth/collections').
                // routeMatch has the method stripped ('auth/collections'), so
                // passing it meant no rule in AppAuthorization::routePolicy()
                // ever matched and every one of them was silently skipped.
                $verdict = $this->authorize($this->routeprivacy, $this->routeKey);

                if ($verdict->allowed) {
                    $this->authorized = true;
                } elseif ($verdict->expired) {
                    // An expired token mid token-exchange is expected - that is
                    // the request that replaces it - so it must not bounce.
                    if ($this->url["path"] != 'token-exchange') {
                        // Before destMatch is thrown away - see adoptDeclaredContentType().
                        $this->adoptDeclaredContentType();
                        $destScript = '401-EXP';
                        $this->destMatch = '401-EXP';
                        if ($this->debug) { header("Error-Log: Expired JWT"); }
                    }
                } else {
                    $this->adoptDeclaredContentType();
                    $destScript = (string)$verdict->code; // '401' or '403'
                    $this->destMatch = $destScript;

                    // An unauthenticated hit on a private route is routine when
                    // SSO is on - it is what triggers the login redirect - so it
                    // is not worth logging.
                    $ssoLoginExpected = ($verdict->code == 401)
                                     && isset($this->auth->sso) && $this->auth->sso
                                     && $this->routeprivacy != 'application'
                                     && $this->routeprivacy != 'sdk';

                    if (!$ssoLoginExpected) {
                        error_log("Router: {$verdict->message}");
                    }
                    if ($this->debug) { header("Error-Log: {$verdict->message}"); }
                }
            }
        }

        // error_log("routeMatch:".$this->routeMatch);
        // error_log("destMatch:".$this->destMatch);

        // If a match is found, the type of call is determined. At this point it might be a script being called or a method/function
        // In either case, a script file containing the script/method/function must be defined
        // If the destination starts with json::, the result of the call is handled as a json string
        // If the destination starts with string::, the result of the call is handled as a string
        if ($this->destMatch) {
            // The content type can be overriden
            if (substr($this->destMatch, 0, 6) == 'json::') {
                $this->contentType = 'json';
                $this->destMatch = substr($this->destMatch, 6);
            } elseif (substr($this->destMatch, 0, 6) == 'text::') {
                $this->contentType = 'text';
                $this->destMatch = substr($this->destMatch, 6);
            } elseif (substr($this->destMatch, 0, 6) == 'html::') {
                $this->contentType = 'html';
                $this->destMatch = substr($this->destMatch, 6);
            } elseif (substr($this->destMatch, 0, 6) == 'none::') {
                $this->contentType = 'none';
                $this->destMatch = substr($this->destMatch, 6);
            } elseif (substr($this->destMatch, 0, 6) == 'void::') {
                $this->contentType = 'none';
                $this->destMatch = substr($this->destMatch, 6);
            }

            // At this point, the response type has been determined
            // The proper content type header is set
            if ($this->contentType == 'text') {
                header('content-type: text/plain; charset=UTF-8');
            } elseif ($this->contentType == 'html') {
                header('content-type: text/html; charset=UTF-8');
            } elseif ($this->contentType == 'json') {
                header('content-type: application/json; charset=UTF-8');
            } elseif ($this->contentType == 'none') { // If no content type is defined, it shouldnt be returned
                // header('content-type: text/html');
            }

            // The destination itself (or part of it) can now be determined by a parameter value
            // So each parameter is searched for within the matched destination
            for($i=0; $i<count($this->params); $i++) {
                $pos = strpos($this->destMatch,'{'.$this->params[$i].'}');
                if($pos !== false) {  // Script and class/function
                    $this->destMatch = str_replace( '{'.$this->params[$i].'}', $this->paramValues[$i], $this->destMatch);
                    $destMethod = substr( $this->destMatch, $pos+2);
                }
            }

            $pos = strpos($this->destMatch,'::');
            if($pos !== false) {  // Script and class/function
                $destScript = substr( $this->destMatch, 0, $pos);
                $destMethod = substr( $this->destMatch, $pos+2);
            } else { // Script only
                $destScript = $this->destMatch;
                $destMethod = '';
            }

        } else {

            // At this point, the response type has been determined
            // The proper content type header is set
            if ($this->contentType == 'text') {
                header('content-type: text/plain; charset=UTF-8');
            } elseif ($this->contentType == 'html') {
                header('content-type: text/html; charset=UTF-8');
            } elseif ($this->contentType == 'json') {
                header('content-type: application/json; charset=UTF-8');
            } elseif ($this->contentType == 'none') { // If no content type is defined, it shouldnt be returned
                // header('content-type: text/html');
            }

            if ( ( $this->page == '400' ) || ( $this->page == '401' ) || ( $this->page == '401-EXP' )|| ( $this->page == '403' ) || ( $this->page == '404' ) ) {
                $destScript = $this->page;
            } elseif ( $this->partsMatch ) {
                error_log(("Route '{$this->routeMatch}' has no destination"));
                if ($this->debug) {
                    header("Error-Log: Route '{$this->routeMatch}' has no destination");
                }
                $destScript = '400'; // Forces a 400 error
            } else {
                $destScript = '404'; // Forces a 404 error
            }
        }

        // error_log("destScript:".$destScript);

        $result = null;
        // Every handler runs inside this try. requireRole(), requirePermission()
        // and requireOwner() report a refusal by THROWING (code 403), and nothing
        // caught them: PHP answered a bare 500 with no body. A thrown exception
        // whose code is a 4xx status now becomes that status, with its message;
        // anything else becomes a 500 whose detail goes to the error log only.
        try {
            // The file containing the script/method/function must exist
            if ($destScript) {

                if ( ($destScript != '400') && ($destScript != '401') && ($destScript != '401-EXP') && ($destScript != '403') && ($destScript != '404') && ($destScript != '429') ) { // Error scripts are handled at the end

                    if (file_exists($this->basedir.$destScript)) {

                        if ($destMethod) {
                            // Separates Class, Method and Parameters
                            // Class and Method can be separated by :: meaning static method is called
                            // or by -> meaning a class object must be instantiated for the method to be called
                            $pos = strpos($destMethod,'::');
                            if ($pos !== false) {
                                $destClass = substr( $destMethod, 0, $pos);
                                $destMethod = substr( $destMethod, $pos+2);
                                $methodCall = 'static';
                            } else {
                                $pos = strpos($destMethod,'->');
                                if($pos !== false) {
                                    $destClass = substr( $destMethod, 0, $pos);
                                    $destMethod = substr( $destMethod, $pos+2);
                                    $methodCall = 'object';
                                } else {
                                    $pos = strpos($destMethod,':.');
                                    if($pos !== false) {
                                        $destClass = substr( $destMethod, 0, $pos);
                                        $destMethod = substr( $destMethod, $pos+2);
                                        $methodCall = 'func';
                                    } else {
                                        $destClass = "";
                                    }
                                }
                            }

                            // error_log("destClass:".$destClass);
                            // error_log("destMethod:".$destMethod);

                            // If the destination method has parameters, the list of parameters is obtained
                            $pos = strpos($destMethod,'(');
                            if($pos !== false) {
                                $pos2 = strpos($destMethod,')', $pos);
                                if($pos2 !== false) {
                                    $destParamStr = trim(substr( $destMethod, $pos+1, $pos2-$pos-1));
                                    $destMethod = substr( $destMethod, 0, $pos);
                                    if ($destParamStr) {
                                        $destParams = explode(',', $destParamStr);
                                        if (count($destParams)) {
                                            $this->hasParams = true;
                                            $allParams = true;
                                        }

                                        // error_log("destParams:".$destParamStr);
                                        // error_log("destMethod:".$destMethod);
                                        // error_log("destParams:".print_r($destParams, TRUE));

                                        // Each parameter being called is substituted for the corresponding value from the list of parameters obtained from the URL
                                        // Parameter count might be different between the call and the function definition, because of default values
                                        // All non static parameters on the destination side must be replaced for the call to be valid
                                        foreach($destParams as $destParam) {
                                            // Some of the parameters being used in the call could be static values, so only those that start with a : are subsituted
                                            $destParam = trim($destParam);
                                            if ($destParam !== '' && $destParam !== null && $destParam !== false) { // Allows values like 0 or the string false
                                                if ($destParam[0] == ":") {
                                                    $paramFound = false;
                                                    for($i=0; $i<count($this->params); $i++) {
                                                        if ($this->params[$i] == $destParam) {
                                                            $callValues[] = $this->paramValues[$i];
                                                            $paramFound = true;
                                                            break;
                                                        }
                                                    }
                                                    if (!$paramFound) {
                                                        $allParams = false;
                                                    }
                                                } else {
                                                    // Removes quotes from static values so they can be called properly later on
                                                    $callValues[] = trim(trim($destParam, "'"), '"');
                                                }
                                            }
                                        }
                                    }
                                }
                            }
                            // error_log($this->basedir.$destScript." - callValues:".print_r($callValues, TRUE));

                            require_once($this->basedir.$destScript); // Includes the file with the class and/or methods
                            if (!$allParams) {
                                // An error is logged to allow for debugging, but the response should be a 400 Bad Request
                                error_log("Route {$this->routeMatch} has incorrect number of parameters");
                                if ($this->debug) {
                                    header("Error-Log: Route {$this->routeMatch} has incorrect number of parameters");
                                }
                                $destScript = '400'; // Forces a 400 error
                                $result = false;
                            } elseif ($destClass) {  // Separate treatment if it's part of a class
                                if ($methodCall == 'static') { // Calls a static method
                                    if (class_exists($destClass)) {
                                        if (is_callable(array($destClass, $destMethod))) {
                                            if ($this->hasParams) {
                                                $func = $destClass."::".$destMethod;
                                                $result = $func(...$callValues);
                                                // error_log("callClassFunct w/ Params:".print_r($callValues, TRUE));
                                            } else {
                                                $func = $destClass."::".$destMethod;
                                                $result = $func();
                                            }
                                        } else { // Method isn't callable
                                            // An error is logged to allow for debugging, but the response should be a 400 Bad Request
                                            error_log("Method {$destClass}::{$destMethod} not callable");
                                            if ($this->debug) {
                                                header("Error-Log: Method {$destClass}::{$destMethod} not callable");
                                            }
                                            $destScript = '400'; // Forces a 400 error
                                            $result = false;
                                        }
                                    } else { // Method isn't callable because the class isn't defined
                                        // An error is logged to allow for debugging, but the response should be a 400 Bad Request
                                        error_log("Class {$destClass}is not defined");
                                        if ($this->debug) {
                                            header("Error-Log: Class {$destClass} is not defined");
                                        }
                                        $destScript = '400'; // Forces a 400 error
                                        $result = false;
                                    }
                                } elseif ($methodCall == 'func') { // Temporary test using call_user_func
                                    if (class_exists($destClass)) {
                                        if (is_callable(array($destClass, $destMethod))) {
                                            if ($this->hasParams) {
                                                $result = call_user_func_array(array($destClass, $destMethod), $callValues);
                                                // error_log("callClassFunct w/ Params:".print_r($callValues, TRUE));
                                            } else {
                                                $result = call_user_func(array($destClass, $destMethod));
                                                // error_log("callClassFunct");
                                            }
                                        } else { // Method isn't callable
                                            // An error is logged to allow for debugging, but the response should be a 400 Bad Request
                                            error_log("Method {$destClass}::{$destMethod} not callable");
                                            if ($this->debug) {
                                                header("Error-Log: Method {$destClass}::{$destMethod} not callable");
                                            }
                                            $destScript = '400'; // Forces a 400 error
                                            $result = false;
                                        }
                                    } else { // Method isn't callable because the class isn't defined
                                        // An error is logged to allow for debugging, but the response should be a 400 Bad Request
                                        error_log("Class {$destClass}is not defined");
                                        if ($this->debug) {
                                            header("Error-Log: Class {$destClass} is not defined");
                                        }
                                        $destScript = '400'; // Forces a 400 error
                                        $result = false;
                                    }
                                } else { // First instantiates an object then makes the call
                                    $func = $destMethod;
                                    if (class_exists($destClass)) {
                                        // The REQUEST'S OWN auth / authz objects for Auth->
                                        // and AppAuthorization-> destinations, never fresh ones.
                                        // A new Auth knew nothing the entry point had read: on
                                        // POST token-refresh it had no refresh token (the global
                                        // $auth had already read the cookie - and rotated it), so
                                        // every in-session refresh answered 401 and the SPA
                                        // logged the user out. A new AppAuthorization similarly
                                        // lost which local user the gate had resolved. One object
                                        // per role per request: global $auth, $router->auth,
                                        // Authorization::auth() and $this now agree.
                                        if (is_object($this->auth) && $this->auth instanceof $destClass) {
                                            $classObj = $this->auth;
                                        } elseif (is_object($this->authz) && $this->authz instanceof $destClass) {
                                            $classObj = $this->authz;
                                        } else {
                                            $classObj = new $destClass;
                                        }
                                        if (is_callable(array($classObj, $destMethod))) {
                                            if ($this->hasParams) {
                                                $func = $destMethod;
                                                $result = $classObj->$func(...$callValues);
                                                // error_log("callClassFunct w/ Params:".$destClass.".".$func.":".print_r($callValues, TRUE));
                                            } else {
                                                $result = $classObj->$func();
                                                // $result = (new $destClass)->$func();
                                                // error_log("callClassFunct");
                                            }
                                        } else { // Method isn't callable
                                            // An error is logged to allow for debugging, but the response should be a 400 Bad Request
                                            error_log("Method {$destClass}->{$destMethod} not callable");
                                            if ($this->debug) {
                                                header("Error-Log: Method {$destClass}->{$destMethod} not callable");
                                            }
                                            $destScript = '400'; // Forces a 400 error
                                            $result = false;
                                        }
                                    } else { // Method isn't callable because the class isn't defined
                                        // An error is logged to allow for debugging, but the response should be a 400 Bad Request
                                        error_log("Class {$destClass}is not defined");
                                        if ($this->debug) {
                                            header("Error-Log: Class {$destClass} is not defined");
                                        }
                                        $destScript = '400'; // Forces a 400 error
                                        $result = false;
                                    }
                                }
                            } else {  // The destMethod is a function, not part of a class
                                // error_log("destMethod:".$destMethod);
                                if (is_callable($destMethod)) {
                                    if ($this->hasParams) {
                                        $result = call_user_func_array($destMethod, $callValues);
                                        // error_log("callFunct w/ Params:".print_r($paramValues, TRUE));
                                    } else { // Method isn't callable
                                        $result = call_user_func($destMethod);
                                        // error_log("callFunct");
                                    }
                                } else {
                                    // An error is logged to allow for debugging, but the response should be a 400 Bad Request
                                    error_log("Method {$destMethod} not callable");
                                    if ($this->debug) {
                                        header("Error-Log: Method {$destMethod} not callable");
                                    }
                                    $destScript = '400'; // Forces a 400 error
                                    $result = false;
                                }
                            }

                        } else { // No method/function was stated, just a script
                            $queryString = '';

                            if ($this->hasParams) {
                                for($i=0; $i<count($this->params); $i++) {
                                    $_GET[trim($this->params[$i], ':')] = $this->paramValues[$i];
                                    $_REQUEST[trim($this->params[$i], ':')] = $this->paramValues[$i];
                                }
                            }

                            require($this->basedir.$destScript);
                            $result = true;
                        }

                    } else { // The destination script does not exist
                        // An error is logged to allow for debugging, but the response should be a 400 Bad Request
                        error_log("Script {$this->basedir}{$destScript} does not exist");
                        if ($this->debug) {
                            header("Error-Log: Script {$destScript} does not exist");
                        }
                        $destScript = '400'; // Forces a 400 error
                        $result = false;
                    }

                }

            } else { // If no destination is defined for a route, it is technically correct, but an error as far as the router is concerned. An error is returned
                error_log("Route {$this->routeMatch} has no destination");
                if ($this->debug) {
                    header("Error-Log: Route {$this->routeMatch} has no destination");
                }
                $destScript = '400'; // Forces a 400 error
                $result = false;
            }
        } catch (Throwable $e) {
            $code = (int)$e->getCode();
            if ($code >= 400 && $code < 500) {
                $result = new AppResponse(false, ['message' => $e->getMessage(), 'code' => (string)$code], $code);
            } else {
                error_log("Route {$this->routeKey}: uncaught " . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
                if ($this->debug) {
                    header('Error-Log: ' . str_replace(["\r", "\n"], ' ', get_class($e) . ': ' . $e->getMessage()));
                }
                $result = new AppResponse(false, ['message' => 'Internal server error', 'code' => '500'], 500);
            }
        }

        // If the result is an AppResponse object, we can use it to set the response code
        // and potentially trigger a standard error page.
        if ($result instanceof AppResponse) {
            $this->responseCode = $result->code;

            // A limited route refused the credentials it was given: one more
            // failed attempt for this caller (setRoutes(), 'limits').
            if ($this->responseCode === 401 && $this->routeprivacy == 'public' && isset($this->limits[$this->routeKey])) {
                $this->attemptsFailed($this->routeKey, $this->limits[$this->routeKey]);
            }

            // AppResponse puts its payload in ->data on success and in ->error
            // on failure - it is one or the other, never both. This read only
            // ever looked at ->data, so EVERY failing handler in the codebase
            // emitted the literal `null` as its body: the status code arrived,
            // the message explaining it did not. Callers were left inferring a
            // 403 from the number alone.
            //
            // Not confined to the new application routes, because the bug is
            // not confined to them - the third-party API just made it
            // impossible to live with, since a customer's server integrating
            // against this has no dashboard to look at and nothing but the
            // response body to debug from.
            $result = $result->success ? $result->data : $result->error;

            // If the code matches a special error script, set destScript to trigger it.
            if (
                $this->responseCode === 400 || $this->responseCode === 401 ||
                $this->responseCode === 403 || $this->responseCode === 404
            ) {
                if ($result == (string)$this->responseCode) {
                    $destScript = (string)$this->responseCode;
                }
            }
        }


        // At this point, the response to be sent has been determined, and if a script/function/method was intended to be run, it has
        // If void is chosen as the content type, it is overriden if the response is an error code
        if ($this->contentType == 'void') {
            if ( ($destScript == '400') || ($destScript == '401') || ($destScript == '401-EXP') || ($destScript == '404') || ($destScript == '429') ) {
                header('content-type: text/plain; charset=UTF-8');
            }
        }
        if ($this->debug) {
            header("Access-Control-Expose-Headers: Error-Log, Error-Log-Redirect, Error-Log-Return");
            header("Error-Log-Redirect: Direct 401");
        }

        // Handles error script or valid responses
        $errFile = '';
        if ($destScript == '400') {

            // header('HTTP/1.1 400 Bad Request');
            http_response_code(400);
            if ($this->contentType == 'json') {
                $errFile = '400json.php';
            } elseif ($this->contentType == 'html') {
                $errFile = '400html.php';
            } else {
                $errFile = '400.php';
            }
            $this->include_error_file($errFile);

        } elseif ($destScript == '403') {

            // header('HTTP/1.1 403 Forbidden');
            http_response_code(403);
            if ($this->contentType == 'json') {
                $errFile = '403json.php';
            } elseif ($this->contentType == 'html') {
                $errFile = '403html.php';
            } else {
                $errFile = '403.php';
            }
            $this->include_error_file($errFile);

        } elseif ($destScript == '429') {

            // Too many failed attempts on a limited route (setRoutes(), 'limits').
            http_response_code(429);
            header('Retry-After: ' . max(1, (int)$this->retryAfter));
            if ($this->contentType == 'json') {
                $errFile = '429json.php';
            } elseif ($this->contentType == 'html') {
                $errFile = '429html.php';
            } else {
                $errFile = '429.php';
            }
            $this->include_error_file($errFile);

        } elseif ($destScript == '404') {

            // header('HTTP/1.1 404 Not Found');
            http_response_code(404);
            if ($this->contentType == 'json') {
                $errFile = '404json.php';
            } elseif ($this->contentType == 'html') {
                $errFile = '404html.php';
            } else {
                $errFile = '404.php';
            }
            $this->include_error_file($errFile);

        } elseif ($destScript == '401') {

            $continue2error = true;
            // The application route class is excluded on purpose. $auth->sso is
            // set globally by the entry point and is only cleared once a token
            // has been parsed, so a request arriving with NO token still has it
            // set - and a customer's server calling an application endpoint
            // unauthenticated would be answered with a 302 to a human login page
            // instead of a status code it can act on. Machines get status codes.
            // The sdk class likewise: its caller is an upload widget on another
            // site, which must SEE the 401 to fetch a fresh upload token.
            // And any route answering json or text, whatever its class: that is an
            // API call (an integration's server, or the SPA's fetch), and a 302 to
            // an HTML login page is useless to it - fetch follows the redirect and
            // parses the login page. Only page routes (html, none) redirect.
            if (isset($this->auth->sso) && $this->auth->sso && !in_array($this->routeprivacy, ['application', 'sdk'], true) && !in_array($this->contentType, ['json', 'text'], true)) { // If SSO is being used for authentication, and the user is not authenticated, a redirection to the SSO login screen occurs
                if (!$this->redirected) { // If the call has already been redirected and the user is still not authorized, it stops trying, in order to avoid infinite loops
                    $continue2error = false;
                    $this->auth->requestSSOLogin();
                }
            }

            if ($continue2error) {
                // header('HTTP/1.1 401 Unauthorized');
                http_response_code(401);
                if ($this->contentType == 'json') {
                    $errFile = '401json.php';
                } elseif ($this->contentType == 'html') {
                    $errFile = '401html.php';
                } else {
                    $errFile = '401.php';
                }
                $this->include_error_file($errFile);
            }

        } elseif ($destScript == '401-EXP') {

            $continue2error = true;
            // The application route class is excluded on purpose. $auth->sso is
            // set globally by the entry point and is only cleared once a token
            // has been parsed, so a request arriving with NO token still has it
            // set - and a customer's server calling an application endpoint
            // unauthenticated would be answered with a 302 to a human login page
            // instead of a status code it can act on. Machines get status codes.
            // The sdk class likewise: its caller is an upload widget on another
            // site, which must SEE the 401 to fetch a fresh upload token.
            // And any route answering json or text, whatever its class: that is an
            // API call (an integration's server, or the SPA's fetch), and a 302 to
            // an HTML login page is useless to it - fetch follows the redirect and
            // parses the login page. Only page routes (html, none) redirect.
            if (isset($this->auth->sso) && $this->auth->sso && !in_array($this->routeprivacy, ['application', 'sdk'], true) && !in_array($this->contentType, ['json', 'text'], true)) { // If SSO is being used for authentication, and the user is not authenticated, a redirection to the SSO login screen occurs
                if (!$this->redirected) { // If the call has already been redirected and the user is still not authorized, it stops trying, in order to avoid infinite loops
                    $continue2error = false;
                    $this->auth->requestSSOLogin();
                }
            }

            if ($continue2error) {
                // header('HTTP/1.1 401 Unauthorized');
                http_response_code(401);
                if ($this->contentType == 'json') {
                    $errFile = '401expiredjson.php';
                } elseif ($this->contentType == 'html') {
                    $errFile = '401expiredhtml.php';
                } else {
                    $errFile = '401expired.php';
                }
                $this->include_error_file($errFile);
            }

        } else {

            http_response_code($this->responseCode);

            if ($this->contentType == 'text') {
                if (is_scalar($result)) {
                    echo $result;
                } elseif ($this->json_validator($result)) {
                    echo $result;
                } else {
                    // echo json_encode($result, JSON_PRETTY_PRINT);
                    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                }
            } elseif ($this->contentType == 'html') {
                if (is_scalar($result)) {
                    echo $result;
                } else {
                    // echo json_encode($result, JSON_PRETTY_PRINT);
                    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                }
            } elseif ($this->contentType == 'json') {
                // if (!empty($result)) { // This check for an empty result needs to be validated, to see if it is actually needed.
                    // It normally shouldn't. It was added by someone because they were echoing html while setting up for a json result.
                    // Maybe if there is no result, an error occurs.
                    // Also, the same devs tend to echo html pages called through the middleware using html:: resturn types
                if ($this->json_validator($result)) {
                    echo $result;
                } else {
                    // echo json_encode($result);
                    echo json_encode($result, JSON_UNESCAPED_SLASHES);
                }
                // }
            } elseif ($this->contentType == 'none') {
            } elseif ($this->contentType == 'void') {
            }
        }

        // error_log("*********************");
        exit;

    }

    private function findRoute($routesArr) {
        // Goes through the list of possible routes to find a match for the URL being called
        foreach($routesArr as $route => $destination) {
            // error_log("route:".$route);
            // error_log("destination:".$destination);
            $routeKey = $route; // kept whole - $route is reduced to its path below
            $explodeMethod = explode('::', $route);

            if (count($explodeMethod) === 1) {
                $route = isset($explodeMethod[0]) ? $explodeMethod[0] : '';
            } elseif (count($explodeMethod) === 2) {
                $method = isset($explodeMethod[0]) ? $explodeMethod[0] : '';
                $route = isset($explodeMethod[1]) ? $explodeMethod[1] : '';
                // If a method is specified (GET, POST, etc), it has to match the method being used for the call
                if($this->url['method'] !== $method){
                    continue;
                }
            }

            // Breaks the possible route into parts
            if ($route == '') {
                $routeParts = [];
            } else {
                $routeParts = explode('/', $route);
            }

            $this->params = [];
            $this->paramValues = [];
            $this->hasParams = false;

            // A last part written :name* is a trailing catch-all: it takes the
            // rest of the URL, zero or more segments, as one value joined with /
            // ('' when there are none). Each segment is urldecoded like any
            // other parameter, so the handler must still reject '..' itself.
            $restParam = null;
            $fixedCount = count($routeParts);
            if ($fixedCount && substr($routeParts[$fixedCount - 1], 0, 1) === ':' && substr($routeParts[$fixedCount - 1], -1) === '*') {
                $restParam = substr($routeParts[$fixedCount - 1], 0, -1);
                $fixedCount--;
            }

            // If the possible route has the same number of parts as the URL, it checks for a match
            if ($restParam === null ? $fixedCount == $this->partCount : $this->partCount >= $fixedCount) {
                $this->partsMatch = true;
                for($i=0; $i<$fixedCount; $i++) {
                    // Any non-matching segment breaks the possible match
                    if ($routeParts[$i][0] != ":") { // Route parts that start with a : are parameters, so they won't match a specific string
                        if ( ($this->routecase == 'strict') && ($this->urlParts[$i] != $routeParts[$i]) ) {
                            $this->partsMatch = false;
                            break;
                        } elseif ( ($this->routecase == 'loose') && (strtolower($this->urlParts[$i]) != strtolower($routeParts[$i])) ) {
                            $this->partsMatch = false;
                            break;
                        }
                    }
                    // If the route is found to have parameters, a list of the parameters and its value is kept
                    if ($routeParts[$i][0] == ":") {
                      $this->params[] = $routeParts[$i];
                      $this->paramValues[] = urldecode($this->urlParts[$i]);
                      $this->hasParams = true;
                    }
                }
                if ($this->partsMatch && $restParam !== null) {
                    $this->params[] = $restParam;
                    $this->paramValues[] = implode('/', array_map('urldecode', array_slice($this->urlParts, $fixedCount)));
                    $this->hasParams = true;
                }
                if ($this->partsMatch) {
                    $this->routeFound = true;
                    $this->routeMatch = $route;
                    $this->routeKey = $routeKey;
                    $this->destMatch = $destination;
                    break;
                }
            }
        }
    }

    /* ************************************************************************
     *     Gates and limits (3.5.0)
     ************************************************************************* */

    /** A POST from a gate's form: right password, back to the page; else the form again. */
    private function tryGate($password) {
        $scope = $this->gateScope($password);
        if ($wait = $this->attemptsBlocked($scope, [null, null])) {
            $this->answerGate(429, '', $wait);
        }
        // Nothing typed is not a guess: the form again, nothing counted.
        if (!RouterGate::entered()) {
            $this->answerGate(401, '', 0);
        }
        if (!RouterGate::matches($password)) {
            $wait = $this->attemptsFailed($scope, [null, null]);
            $this->answerGate($wait ? 429 : 401, $wait ? '' : 'That password is not right.', $wait);
        }
        RouterGate::unlock($password);
        header('Location: ' . $this->request_uri, true, 303);
        exit;
    }

    /**
     * A gate's attempts scope: the routes it opens ('gate GET::instructions,
     * GET::help'), one count for all of them. Readable in sec_attempts, and
     * never the password.
     */
    private function gateScope($password) {
        return 'gate ' . implode(', ', array_keys($this->gates, $password, true));
    }

    /** The gate's form (errors/gate.php, or the project's own gate.php), and stop. */
    private function answerGate($status, $error, $wait) {
        http_response_code($status);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
        if ($wait) {
            header('Retry-After: ' . (int)$wait);
        }
        $this->gateForm = ['action' => $this->request_uri, 'field' => RouterGate::FIELD, 'error' => (string)$error, 'wait' => (int)$wait];
        $this->include_error_file('gate.php');
        exit;
    }

    /** Seconds this caller must wait on $scope; 0 without modules/attempts.php. */
    private function attemptsBlocked($scope, array $limit) {
        return class_exists('Attempts') ? Attempts::blocked($scope, $limit[0], $limit[1]) : 0;
    }

    /** Count a failure on $scope; seconds to wait if that reached the limit. */
    private function attemptsFailed($scope, array $limit) {
        return class_exists('Attempts') ? Attempts::failed($scope, $limit[0], $limit[1]) : 0;
    }

    private function json_validator($data) {
        if (!empty($data)) {
          return is_string($data) && is_array(json_decode($data, true)) ? true : false;
        }
        return false;
    }

    private function include_error_file($errFile) {
        global $router, $auth;

        // A project may override any error page by putting a file of the same
        // name in its base directory; otherwise the router's own, which live
        // in errors/ beside this file (moved from lib/ with it, 2026-10-24).
        $ownFile = __DIR__ . "/errors/" . $errFile;
        if (file_exists($this->basedir.$errFile)) {
            require($this->basedir.$errFile);
        } elseif (file_exists($ownFile)) {
            require($ownFile);
        } else {
            error_log($ownFile." file not found");
        }
    }

}