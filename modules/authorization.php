<?php
// Version 1.1.1 - CSRF note points at Auth::cookieCredentialAllowed; 1.1.0 default role ladder; ownerScope() fails closed without a user id
//
// AUTHORIZATION - "may they?"
//
// Authentication (modules/authentication.php) establishes WHO is calling. This decides
// what that caller is allowed to reach. The two were previously tangled: the
// router granted access to any private route on the strength of a valid token,
// with no check of the token's TYPE or the caller's ROLE.
//
// That was a real hole. isValid() returns true for a BFF token exactly as it
// does for an SSO one, so the moment BFF tokens existed, one would have opened
// every private route in the application - and a BFF token is obtainable by
// anyone who can load a page. authorizeRoute() below is what closes it.
//
// (CSRF itself is handled in Auth: the shared login flows keep the access
// token out of cookies (Auth::setAuthCookies), and a credential that does come
// from a cookie only counts on a non-GET request from an allowed origin
// (Auth::cookieCredentialAllowed). BFF tokens exist to gate routes that need
// no login, not to defend against CSRF.)
//
// This class holds the generic machinery. The project supplies the policy it
// runs on by extending it - see controllers/authorization.php.

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

class Authorization {

    /* ---- Route classes -------------------------------------------------- */
    const ROUTE_PUBLIC     = 'public';     // No credentials
    const ROUTE_RESTRICTED = 'restricted'; // Any validated token; BFF is the floor
    const ROUTE_PRIVATE    = 'private';    // SSO or API token, plus route policy
    const ROUTE_PROTECTED  = 'protected';  // IP allowlist, no token
    /**
     * A registered third-party application's own API surface.
     *
     * Admits Auth::TYPE_APP and NOTHING ELSE - not even a superadmin's SSO
     * token, and not an `api` token. That is a deliberate asymmetry with every
     * other class here, which widen as the credential gets stronger.
     *
     * The reason is that these handlers do not ask "is this caller allowed?"
     * in the usual sense. They read the bucket, the path prefix and the app id
     * straight off the token's claims and scope every query to them. A token
     * of any other type has no such claims, so a handler reached by one would
     * be scoping against nulls - which in SQL silently matches nothing, or, in
     * the paths that build an S3 key from a prefix, matches the bucket root.
     * Refusing at the gate means that case cannot arise rather than having to
     * be defended against in each of a dozen handlers.
     */
    const ROUTE_APPLICATION = 'application';

    /**
     * A registered app's BROWSER surface - the upload widget embedded on the
     * customer's web pages (sdk/:appID/upload/*, sdk/:appID/folder/create).
     *
     * These routes were public, each handler checking the app's browser key
     * for itself. They are gated here now so the decision is made in one
     * place, before any handler runs, and so a second credential can be
     * offered: a short-lived Auth::TYPE_UPLOAD token minted by the app's own
     * server for one of its users.
     *
     * Unlike every other class, a request here may carry NO token and still
     * be admitted - with the app's browser key, when that app still accepts
     * one. Which credentials an app accepts is per-app data
     * (sdk_apps.sdk_BrowserAuth), so the decision belongs to the project:
     * authorizeSdkRoute() below refuses everything until a project overrides
     * it. The CORS preflights for these paths stay public - a browser sends a
     * preflight without credentials, so there is nothing here to check.
     */
    const ROUTE_SDK = 'sdk';

    /**
     * The authenticated caller.
     *
     * @return Auth|null
     */
    protected function auth() {
        global $auth;
        return $auth ?? null;
    }

    /* ************************************************************************
    *     Caller type
    ************************************************************************* */

    /**
     * @return string|null sso|api|bff
     */
    public function callerType() {
        $auth = $this->auth();
        return $auth ? $auth->type : null;
    }

    public function isSsoCaller() {
        return $this->callerType() === Auth::TYPE_SSO;
    }

    public function isBffCaller() {
        return $this->callerType() === Auth::TYPE_BFF;
    }

    /**
     * Whether this request is authenticated by an API key rather than SSO.
     *
     * API tokens act on behalf of an owner rather than being one, so they carry
     * no user id of its own.
     *
     * Now a pure TYPE check. It used to also return true whenever ssoUserID was
     * empty, which was a workable shorthand while SSO was the only way to be a
     * person - but a local-login user has no SSO id either, so that shorthand
     * would have classified every locally authenticated person as an
     * integration and mis-attributed their writes in actor().
     */
    public function isApiCaller() {
        $auth = $this->auth();
        if (!$auth) {
            return false;
        }
        return $auth->type === Auth::TYPE_API;
    }

    /* ************************************************************************
    *     Roles
    ************************************************************************* */

    /**
     * The caller's role names, lowercased.
     *
     * The JWT carries `roles` as an array of {id, name} objects, but this
     * tolerates plain strings and associative arrays too - the shape has not
     * been uniform historically.
     *
     * @return array
     */
    public function roleNames() {
        $auth = $this->auth();
        $roles = $auth->roles ?? [];

        if (!is_array($roles)) {
            return [];
        }

        $names = [];
        foreach ($roles as $role) {
            if (is_object($role) && isset($role->name)) {
                $names[] = strtolower((string)$role->name);
            } elseif (is_array($role) && isset($role['name'])) {
                $names[] = strtolower((string)$role['name']);
            } elseif (is_string($role)) {
                $names[] = strtolower($role);
            }
        }

        return $names;
    }

    public function hasRole($role) {
        return in_array(strtolower((string)$role), $this->roleNames(), true);
    }

    /**
     * Role ranking. The ladder shared by debrain-spaces and debrain-shorturl;
     * a project overrides it only to add roles of its own.
     *
     * Names are matched lowercased. Any role not listed ranks 0 and clears
     * nothing, and a rule naming an unknown role always fails (fails closed).
     *
     * @return array name => level
     */
    protected function hierarchy() {
        return [
            'bff'        => 0, // Anonymous frontend caller - never privileged
            'api'        => 1, // An integration acting for an owner
            'user'       => 1,
            'general'    => 1,
            'admin'      => 2,
            'superadmin' => 3,
        ];
    }

    /**
     * Whether the caller holds $minRole or anything above it.
     */
    public function hasMinimumRole($minRole) {
        $hierarchy = $this->hierarchy();
        $required  = $hierarchy[strtolower((string)$minRole)] ?? 0;

        $best = 0;
        foreach ($this->roleNames() as $name) {
            $level = $hierarchy[$name] ?? 0;
            if ($level > $best) {
                $best = $level;
            }
        }

        return $best >= $required && $required > 0;
    }

    /**
     * @throws Exception 403 if the caller lacks the role
     */
    public function requireRole($role) {
        if (!$this->hasMinimumRole($role)) {
            throw new Exception("Insufficient permissions. Role '{$role}' required.", 403);
        }
    }

    /* ************************************************************************
    *     Permissions
    *
    *     The `permissions` claim has been carried in every token since this
    *     system was written and read by nothing. These are what consume it.
    ************************************************************************* */

    /**
     * @return array Lowercased permission names
     */
    public function permissionNames() {
        $auth = $this->auth();
        $permissions = $auth->permissions ?? [];

        if (!is_array($permissions)) {
            return [];
        }

        $names = [];
        foreach ($permissions as $permission) {
            if (is_string($permission)) {
                $names[] = strtolower($permission);
            } elseif (is_object($permission)) {
                $value = $permission->name ?? $permission->permission ?? null;
                if ($value !== null) {
                    $names[] = strtolower((string)$value);
                }
            } elseif (is_array($permission)) {
                $value = $permission['name'] ?? $permission['permission'] ?? null;
                if ($value !== null) {
                    $names[] = strtolower((string)$value);
                }
            }
        }

        return $names;
    }

    public function hasPermission($permission) {
        return in_array(strtolower((string)$permission), $this->permissionNames(), true);
    }

    /**
     * @throws Exception 403 if the caller lacks the permission
     */
    public function requirePermission($permission) {
        if (!$this->hasPermission($permission)) {
            throw new Exception("Insufficient permissions. '{$permission}' required.", 403);
        }
    }

    /* ************************************************************************
    *     Ownership
    ************************************************************************* */

    /**
     * The authenticated SSO user id, or null.
     *
     * Null for an API-key caller, which authenticates as an application rather
     * than a person.
     */
    public function currentUserId() {
        $auth = $this->auth();
        if (!$auth) {
            return null;
        }

        // Resolve once per request, lazily. Most requests never ask - public
        // routes, or a caller that is an application rather than a person - and
        // this would otherwise be a database hit on every one of them.
        if (empty($auth->userIdResolved)) {
            $resolved = $this->resolveUserId();
            if ($resolved !== null) {
                $auth->reidentify($resolved);
            } else {
                // Nothing mapped: keep the provisional id and stop asking.
                $auth->userIdResolved = true;
            }
        }

        return !empty($auth->userId) ? (string)$auth->userId : null;
    }

    /**
     * Project hook: map the authenticated principal to a LOCAL user id.
     *
     * An SSO token carries the identity provider's id, which is not necessarily
     * the id this application's own tables use as a foreign key. A project that
     * keeps its own user table overrides this to look the principal up - by SSO
     * id, email, or whatever it keys on - and returns its local id.
     *
     * Returning null leaves the provisional SSO id in place. That is the right
     * answer for a project whose owner columns already hold SSO ids, which is
     * why the default does nothing: adopting this mechanism cannot change
     * behaviour until a project opts in.
     *
     * Called at most once per request, from currentUserId().
     *
     * @return string|int|null Local user id, or null to keep the provisional one
     */
    protected function resolveUserId() {
        return null;
    }

    /**
     * The SSO user id, where one exists.
     *
     * Informational: for matching an application id, syncing a local user row,
     * or reporting who the identity provider thinks this is. NOT for access
     * decisions - use currentUserId().
     *
     * @return string|null
     */
    public function currentSsoUserId() {
        $auth = $this->auth();
        return ($auth && !empty($auth->ssoUserID)) ? (string)$auth->ssoUserID : null;
    }

    /**
     * Whether two owner ids refer to the same user.
     *
     * Compared as strings on purpose. The id arrives from a JSON-decoded JWT so
     * it can be an int, while every owner column is a varchar and comes back
     * from mysqli as a string. A strict 5 !== "5" would lock an owner out of
     * their own rows; a loose 5 == "abc" would hand them someone else's.
     *
     * Empty on either side is never a match: a NULL owner row must not become
     * everybody's row.
     */
    public function sameOwner($a, $b) {
        if ($a === null || $b === null || $a === '' || $b === '') {
            return false;
        }

        return (string)$a === (string)$b;
    }

    /**
     * Build an owner scope as a PREPARED fragment.
     *
     * Superadmin sees everything, everyone else sees only their own rows, with
     * the user id returned as a bind parameter rather than interpolated.
     *
     * UNOWNED ROWS ARE SUPERADMIN-ONLY, and that falls out of the SQL rather
     * than needing a rule of its own: the fragment is `AND <col> = ?`, and in
     * SQL `NULL = 'anything'` is never true, so a row with no owner matches
     * nobody. Superadmin gets no fragment and therefore sees them.
     *
     * Do NOT "fix" this into `(<col> = ? OR <col> IS NULL)`. That would hand
     * every unowned row to every user.
     *
     * Usage:
     *   $scope = $appAuth->ownerScopeFor('url');   // project vocabulary
     *   $sSQL  = "SELECT ... FROM web_url WHERE url_Active = 1 {$scope->sql}";
     *   $rows  = $connObj->preparedQuery($sSQL, $scope->types, $scope->params);
     *
     * THE COLUMN IS REQUIRED. It used to default to 'url_Owner' - this
     * project's short-URL column, sitting in the generic module. That is the
     * worst kind of default: a caller who omitted the argument would silently
     * scope against a column belonging to a table it was not querying, and in
     * another project that column does not exist at all. Projects declare their
     * own columns in AppAuthorization::ownerColumns().
     *
     * @param  string $ownerColumn Column holding the owner id
     * @return object {sql, types, params, userID, isSuperadmin}
     */
    public function ownerScope($ownerColumn) {
        $scope = new stdClass();
        $scope->sql          = '';
        $scope->types        = '';
        $scope->params       = [];
        $scope->userID       = $this->currentUserId();
        $scope->isSuperadmin = $this->isSuperadmin();

        if ($scope->isSuperadmin) {
            return $scope;
        }

        // No user id and not superadmin: match NOTHING. This used to return an
        // empty fragment - i.e. no scope at all, every row - on the theory that
        // callers had already rejected the request. A caller that forgot to
        // would have listed every owner's rows. Failing closed costs a correct
        // caller nothing.
        if (!$scope->userID) {
            $scope->sql = ' AND 1 = 0';
            return $scope;
        }

        // The column name is a caller-supplied literal, never request input, so
        // it is safe to interpolate. The VALUE is bound.
        $scope->sql    = " AND {$ownerColumn} = ?";
        $scope->types  = "s";
        $scope->params = [$scope->userID];

        return $scope;
    }

    /**
     * The role that may act outside its own rows. Projects override.
     *
     * Was the bare literal 'superadmin' inside isSuperadmin(). That is project
     * vocabulary, and burying it in the generic module meant a project using a
     * different name for the same idea had to override the whole method - or,
     * more likely, silently had no elevated role at all.
     *
     * @return string
     */
    protected function elevatedRole() {
        return 'superadmin';
    }

    /**
     * Whether the caller may act outside their own rows.
     *
     * Matched case-insensitively: the codebase compared against both
     * 'superadmin' and 'Superadmin' in different places, so one was always
     * going to be wrong.
     */
    public function isSuperadmin() {
        return $this->hasRole($this->elevatedRole());
    }

    /**
     * @throws Exception 403 if the caller neither owns the resource nor is superadmin
     */
    public function requireOwner($resourceOwner) {
        if ($this->isSuperadmin()) {
            return;
        }
        if (!$this->sameOwner($this->currentUserId(), $resourceOwner)) {
            throw new Exception("Insufficient permissions. Cannot access this resource.", 403);
        }
    }

    /* ************************************************************************
    *     Route authorization - the router's hook
    ************************************************************************* */

    protected function allow() {
        return (object)['allowed' => true, 'code' => 200, 'message' => '', 'expired' => false];
    }

    protected function deny($code, $message, $expired = false) {
        return (object)['allowed' => false, 'code' => $code, 'message' => $message, 'expired' => $expired];
    }

    /**
     * Whether this token has been revoked since it was issued.
     *
     * A signature only proves a token was minted by us; it says nothing about
     * whether it has since been withdrawn. Revocation needs a store, and a
     * store is project infrastructure - hence the hook. Projects that keep one
     * override this; the default assumes nothing is revocable.
     *
     * @return bool
     */
    protected function tokenIsRevoked() {
        return false;
    }

    /**
     * Whether an address may reach a protected route.
     *
     * Entries in _CFG_ALLOWED_PROTECTED_IPS may be bare addresses or CIDR
     * ranges ('10.8.0.0/24' for a VPN subnet). Compared as packed binary by
     * ipInAnyRange(), so '::1' and its long form match. This used to be an
     * in_array() - exact strings only, and stricter than _CFG_TRUSTED_PROXIES
     * for no reason.
     *
     * Public and static so the router's standalone fallback asks the same
     * question rather than keeping its own copy.
     *
     * @param  string $ip From getIp()
     * @return bool
     */
    public static function ipIsAllowedForProtected($ip) {
        if (!defined('_CFG_ALLOWED_PROTECTED_IPS')) {
            return false;
        }
        return ipInAnyRange($ip, _CFG_ALLOWED_PROTECTED_IPS);
    }

    /**
     * Audit hook: a protected route was requested.
     *
     * Protected routes carry no identity, so the address IS the audit trail -
     * which makes recording it the only way to answer "who ran that job?".
     * Projects override this to write to their own log store; the default
     * writes allowed calls to the PHP error log. Refusals are already logged
     * by the router.
     *
     * Must never throw: an audit failure must not change the access decision.
     *
     * @param string $route   The matched route key
     * @param string $ip      Caller address, from getIp()
     * @param bool   $allowed Whether the IP check passed
     */
    protected function recordProtectedAccess($route, $ip, $allowed) {
        if ($allowed) {
            error_log("Protected route {$route} called from {$ip}");
        }
    }

    /**
     * Per-route requirements, keyed by the route pattern as written in
     * routes.php. Projects override this.
     *
     * Each entry may specify 'role', 'permission' and/or 'types'.
     * A route with no entry is reachable by any caller its class admits, which
     * is what every private route did before this layer existed.
     *
     * @return array
     */
    protected function routePolicy() {
        return [];
    }

    /**
     * Apply the per-route policy, if the route has one.
     */
    protected function checkRoutePolicy($route) {
        $policy = $this->routePolicy();

        if (!isset($policy[$route])) {
            return $this->allow();
        }

        $rule = $policy[$route];

        // Settle the caller's identity BEFORE any role or permission is read.
        // A project's resolveUserId() is where locally held roles are merged
        // into the token's (in Spaces, sec_users.usr_Role), and it runs lazily
        // from currentUserId() - which nothing on the gate path called. A
        // role rule was therefore judged on the SSO's roles alone, and a local
        // superadmin was refused. Only done when a rule needs it, because it
        // can cost a database lookup.
        if (isset($rule['role']) || isset($rule['permission'])) {
            $this->currentUserId();
        }

        if (isset($rule['types']) && !in_array($this->callerType(), (array)$rule['types'], true)) {
            return $this->deny(403, "This route is not available to {$this->callerType()} callers.");
        }

        if (isset($rule['role']) && !$this->hasMinimumRole($rule['role'])) {
            return $this->deny(403, "Insufficient permissions. Role '{$rule['role']}' required.");
        }

        if (isset($rule['permission']) && !$this->hasPermission($rule['permission'])) {
            return $this->deny(403, "Insufficient permissions. '{$rule['permission']}' required.");
        }

        return $this->allow();
    }

    /**
     * Decide whether the current caller may reach this route.
     *
     * Called by modules/router/router.php once a route has been matched and classified.
     *
     * @param  string $routeClass public|restricted|private|protected
     * @param  string $route      The matched route, keyed exactly as in routes.php
     *                            ('GET::auth/me'), so it can index routePolicy()
     * @param  array  $params     The route's parameters by name, without the
     *                            colon (['appID' => 'abc']). Only the sdk class
     *                            reads them: which app a request is for is in
     *                            the path, and its credential must be judged
     *                            against that app.
     * @return object {allowed, code, message, expired}
     */
    public function authorizeRoute($routeClass, $route = '', array $params = []) {
        $auth = $this->auth();

        if ($routeClass === self::ROUTE_PUBLIC) {
            return $this->allow();
        }

        // Before the "everything below needs a token" block, because this
        // class may be cleared without one (a browser key). The token checks
        // it does need - validity, expiry, revocation, type - are made inside,
        // once it knows which credential it is looking at.
        if ($routeClass === self::ROUTE_SDK) {
            return $this->authorizeSdkRoute($route, $params);
        }

        // Protected routes are gated on network location ONLY - by design they
        // need no credential. A route that needs to know WHO is calling belongs
        // in the private class instead.
        if ($routeClass === self::ROUTE_PROTECTED) {
            $ip = getIp();
            $allowed = self::ipIsAllowedForProtected($ip);
            $this->recordProtectedAccess($route, $ip, $allowed);
            if (!$allowed) {
                return $this->deny(403, "IP {$ip} is not allowed on protected route {$route}");
            }
            return $this->allow();
        }

        /* ---- Everything below needs a token ----------------------------- */

        if (!$auth || !$auth->access_token) {
            return $this->deny(401, "No credentials supplied for {$routeClass} route {$route}");
        }

        if (!$auth->valid) {
            // A signed token refused for a missing or bad DPoP proof says why;
            // anything else gets the generic message.
            return $this->deny(401, $auth->dpop_error ?: "Invalid token");
        }

        if ($auth->expired) {
            return $this->deny(401, "Expired token", true);
        }

        if ($this->tokenIsRevoked()) {
            return $this->deny(401, "Token has been revoked");
        }

        if ($routeClass === self::ROUTE_RESTRICTED) {
            // Any validated token of THIS APPLICATION'S OWN clears a
            // restricted route - a signed-in user holding an SSO token must
            // not be turned away from a route a wholly anonymous caller can
            // reach. A BFF token additionally has to prove it belongs to this
            // session and origin.
            if ($auth->type === Auth::TYPE_BFF && !$auth->verifyBffBinding()) {
                return $this->deny(403, "BFF token failed its binding checks");
            }

            // TYPE_APP is the exception to "any validated token", because it is
            // the one type that does not belong to this application at all - it
            // belongs to a customer's server, and its authority is a bucket and
            // a path prefix, nothing more. "Anonymous callers may reach this"
            // is a statement about our own front end; it is not an invitation
            // to every integration we have ever issued a key to.
            //
            // Costs nothing today - the restricted class is empty - and that is
            // exactly when to write it. The alternative is remembering this the
            // day the first restricted route is added, by which time the app
            // tokens already exist.
            if ($auth->type === Auth::TYPE_APP) {
                return $this->deny(403, "Application tokens cannot access restricted routes");
            }

            // An upload token for the same reason, and more so: it is held by
            // a customer's visitor, and it authorises uploads into one folder
            // of one app - it is no kind of statement about this application.
            if ($auth->type === Auth::TYPE_UPLOAD) {
                return $this->deny(403, "Upload tokens cannot access restricted routes");
            }

            return $this->checkRoutePolicy($route);
        }

        if ($routeClass === self::ROUTE_APPLICATION) {
            // An EXACT type match, not a minimum. See ROUTE_APPLICATION.
            if ($auth->type !== Auth::TYPE_APP) {
                return $this->deny(403, "Token type '{$auth->type}' cannot access an application route");
            }
            return $this->checkRoutePolicy($route);
        }

        if ($routeClass === self::ROUTE_PRIVATE) {
            // THE GATE THAT DID NOT EXIST.
            //
            // An ALLOWLIST of principal-carrying types, not a BFF exclusion: a
            // BFF token is obtainable by anyone who can load a page, and so
            // would any future type that is handed to a browser. Naming what is
            // permitted means an unanticipated type is refused rather than
            // admitted by omission.
            if (!Auth::typeIsPrivileged($auth->type)) {
                return $this->deny(403, "Token type '{$auth->type}' cannot access a private route");
            }

            // Default-deny for routes nobody wrote a rule for. Without it, a
            // private route added without a routePolicy() entry is open to
            // EVERY privileged type - api included, which on this project is
            // the SSO platform's user-management key and has no business on
            // the dashboard's routes. With it, forgetting the entry closes the
            // route instead of opening it.
            if ($this->privateRoutesRequirePolicy() && !array_key_exists($route, $this->routePolicy())) {
                error_log("Private route '{$route}' has no routePolicy() entry - refused (_CFG_PRIVATE_ROUTES_REQUIRE_POLICY)");
                return $this->deny(403, "This route has no access policy.");
            }

            return $this->checkRoutePolicy($route);
        }

        return $this->deny(403, "Unknown route class '{$routeClass}'");
    }

    /**
     * Decide an `sdk` route. Refuses by default: which credentials an app's
     * browser surface accepts is project data, so a project that declares sdk
     * routes must say how they are cleared. See AppAuthorization.
     *
     * @param  string $route  As keyed in routes.php
     * @param  array  $params Route parameters by name
     * @return object {allowed, code, message, expired}
     */
    protected function authorizeSdkRoute($route, array $params) {
        return $this->deny(403, "SDK route {$route} has no gate in this project");
    }

    /**
     * Whether a private route with no routePolicy() entry is refused (true) or
     * open to every privileged token type (false, the historical behaviour).
     *
     * _CFG_PRIVATE_ROUTES_REQUIRE_POLICY in configuration.php. Off when the
     * constant is absent, so a project porting this file keeps its behaviour
     * until it opts in. Overridable for tests.
     */
    protected function privateRoutesRequirePolicy() {
        return defined('_CFG_PRIVATE_ROUTES_REQUIRE_POLICY') && _CFG_PRIVATE_ROUTES_REQUIRE_POLICY === true;
    }
}
