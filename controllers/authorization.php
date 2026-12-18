<?php
// Version 1.0.0
//
// PROJECT AUTHORIZATION POLICY
//
// modules/authorization.php holds the machinery - how a role ladder is walked,
// how an owner scope becomes a prepared SQL fragment, how a route class is
// enforced. This supplies the data that machinery runs on for THIS project:
// what each route requires, how a principal maps to a local user, and which
// columns hold a row's owner.
//
// This is the file that changes between projects. modules/authentication.php
// and modules/authorization.php are VERSIONED shared modules: every project
// keeps its own copy at the same version (see modules/SHARED.md), so they are
// only changed with a version bump made in every project. Anything this
// project needs differently goes through a hook overridden here:
// routePolicy(), hierarchy(), elevatedRole(), resolveUserId(), ownerColumns(),
// tokenIsRevoked(), recordProtectedAccess(), authorizeSdkRoute().
//
// Template default: people sign in via the SSO, there is no local user table,
// and integrations call with API keys (apikey/token).

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once _CFG_BASEDIR . '/modules/authorization.php';

class AppAuthorization extends Authorization {

    /* ************************************************************************
    *     Project policy
    ************************************************************************* */

    // Role ladder: the shared default in modules/authorization.php (bff 0,
    // api/user/general 1, admin 2, superadmin 3). Override hierarchy() only if
    // this project needs different roles.

    /**
     * The role in this project that may act outside its own rows.
     */
    protected function elevatedRole() {
        return 'superadmin';
    }

    /**
     * Owner column per entity, in THIS project's schema.
     *
     * The generic ownerScope() takes a column and knows nothing about what the
     * columns are called, so the names live here. Stored UNQUALIFIED: the
     * caller supplies a table prefix when the query needs one.
     *
     *   return [
     *       'entry' => 'ent_Owner',
     *   ];
     *
     * @return array entity => column
     */
    protected function ownerColumns() {
        return [];
    }

    /**
     * Owner scope for one of this project's entities.
     *
     * Preferred over calling ownerScope() with a raw column: the entity name is
     * checked, so a typo fails loudly here instead of emitting SQL that scopes
     * against a column the query never selected.
     *
     *   $appAuth->ownerScopeFor('entry')               // AND ent_Owner = ?
     *   $appAuth->ownerScopeFor('entry', 'web_entries') // AND web_entries.ent_Owner = ?
     *
     * @param  string      $entity One of the keys in ownerColumns()
     * @param  string|null $table  Table or alias to qualify with
     * @return object {sql, types, params, userID, isSuperadmin}
     * @throws Exception If the entity is unknown
     */
    public function ownerScopeFor($entity, $table = null) {
        $columns = $this->ownerColumns();

        if (!isset($columns[$entity])) {
            throw new Exception(
                "Unknown owner entity '{$entity}'. Known: " . implode(', ', array_keys($columns)),
                500
            );
        }

        $column = $columns[$entity];

        return $this->ownerScope($table ? "{$table}.{$column}" : $column);
    }

    /**
     * Per-route requirements, keyed exactly as the route is written in
     * routes.php (method prefix included).
     *
     * EVERY private route needs an entry: _CFG_PRIVATE_ROUTES_REQUIRE_POLICY
     * refuses a private route that has none, so forgetting one closes the
     * route rather than opening it to every privileged token type.
     * tests/route-classes.php fails when this map and routes.php disagree.
     *
     * Only private (and restricted) routes consult this map. Protected routes
     * are gated on the IP allowlist alone.
     *
     * Audiences:
     *   $sso         a signed-in person via the SSO
     *   $integration the SSO user, or an API-key integration
     *   $people      a person, judged by role
     */
    protected function routePolicy() {
        $sso         = [Auth::TYPE_SSO];
        $integration = [Auth::TYPE_SSO, Auth::TYPE_API];
        $people      = [Auth::TYPE_SSO, Auth::TYPE_LOCAL];

        $policy = [
            // Identity endpoints answer questions about the caller.
            'GET::auth/me'    => ['types' => $integration],
            'GET::auth/roles' => ['types' => $integration],

            // API keys mint integration credentials - system-wide.
            'POST::apikey/add'    => ['types' => $people, 'role' => 'superadmin'],
            'POST::apikey/reset'  => ['types' => $people, 'role' => 'superadmin'],
            'POST::apikey/revoke' => ['types' => $people, 'role' => 'superadmin'],

            // Store staff CMS: a LOCAL token from cms/auth/login. Roles (admin, store_manager)
            // and store scope are checked in controllers/cms-*.php, so the policy only fixes the token type.
            'GET::api/cms/auth/me'                     => ['types' => [Auth::TYPE_LOCAL]],
            'GET::api/cms/bootstrap'                   => ['types' => [Auth::TYPE_LOCAL]],
            'GET::api/cms/orders'                      => ['types' => [Auth::TYPE_LOCAL]],
            'GET::api/cms/reports'                     => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/orders/:id/status'          => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/orders/:id/items'           => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/sweep/start'                => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/sweep/mark'                 => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/sweep/finish'               => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/products'                   => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/products/:id'               => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/store-products'             => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/store-options'              => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/products/:id/retire'        => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/closures'                   => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/closures/:id/delete'        => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/store-settings'             => ['types' => [Auth::TYPE_LOCAL]],
            'GET::api/cms/categories'                  => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/categories'                 => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/categories/:id'             => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/categories/:id/delete'      => ['types' => [Auth::TYPE_LOCAL]],
            'GET::api/cms/users'                       => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/users'                      => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/users/:id'                  => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/users/:id/reset-secret'     => ['types' => [Auth::TYPE_LOCAL]],
            'GET::api/cms/devices/pending'             => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/devices/:id/reject'         => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/promotions'                 => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/promotions/copy'            => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/promotions/add-stores'      => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/promotions/:id/toggle'      => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/banners'                    => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/banners/copy'               => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/banners/add-stores'         => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/banners/:id/delete'         => ['types' => [Auth::TYPE_LOCAL]],
            'POST::api/cms/catalog/copy'               => ['types' => [Auth::TYPE_LOCAL]],
        ];

        // The project's own private routes go here, e.g.:
        //   'GET::entries'           => ['types' => $sso],
        //   'POST::entries/add'      => ['types' => $integration],
        //   'GET::admin/entries/:id' => ['types' => $people, 'role' => 'superadmin'],

        return $policy;
    }

    /**
     * Consult the sec_sessions store for API tokens.
     *
     * ALWAYS ON: Auth::getApiToken() writes a sec_sessions row for every token
     * it mints, and revoking or resetting the key revokes them all
     * (apikey/revoke, apikey/reset). A token whose row is missing or not
     * 'active' is refused.
     *
     * Not applied to `sso` tokens (the SSO's refresh flow ends those) or `bff`
     * tokens (minted per page render, not stored). One indexed lookup per
     * request on ses_Token (sec_sessions in db/schema.sql).
     */
    protected function tokenIsRevoked() {
        $auth = $this->auth();

        // LOCAL tokens (the CMS staff sign-in, cms/auth/login) are revocable the same way:
        // the staff logout and the password reset both end them through sec_sessions.
        if (!$auth || !in_array($auth->type, [Auth::TYPE_API, Auth::TYPE_LOCAL], true)) {
            return false;
        }

        return !Auth::isSessionActive($auth->jti);
    }

    /* ************************************************************************
    *     Identity
    ************************************************************************* */

    /**
     * Map an authenticated principal to this project's own user id.
     *
     * NOT ACTIVE in the template: there is no sec_users table, so owner
     * columns hold SSO user ids. Returning null keeps the provisional SSO id.
     *
     * A project that DOES keep a local user table overrides this with a lookup
     * (debrain-spaces and debrain-media do):
     *
     *   protected function resolveUserId() {
     *       global $connObj;
     *
     *       $auth = $this->auth();
     *       if (!$auth || $auth->type !== Auth::TYPE_SSO) {
     *           return null;                 // local tokens already carry usr_ID
     *       }
     *
     *       $sSQL = "SELECT usr_ID FROM sec_users
     *                 WHERE usr_SSOUserID = ? AND usr_Status = 'active'
     *                   AND usr_DeletedDate IS NULL LIMIT 1";
     *       $row = $connObj->fetch($sSQL, "s", [$auth->ssoUserID]);
     *
     *       return $row ? $row->usr_ID : null;
     *   }
     *
     * @return string|int|null
     */
    protected function resolveUserId() {
        return null;
    }

    /**
     * Confirm the caller is an authenticated PERSON of this application.
     *
     * Returns the user id, or null. Controllers use the null to bail out before
     * touching the database.
     */
    function checkAuthentication() {
        $auth = $this->auth();
        if (!$auth) {
            return null;
        }

        // An SSO token must belong to THIS application, not merely be signed by
        // an SSO we trust.
        if ($auth->type === Auth::TYPE_SSO) {
            if (!$auth->sso
                || !isset($auth->ssoAppID)
                || ($auth->ssoAppID != _ENV_SSO_APPID)
                || !$auth->ssoUserID) {
                return null;
            }
        } elseif ($auth->type !== Auth::TYPE_LOCAL) {
            // API and BFF callers are not people and have no user id.
            return null;
        }

        // Resolved through currentUserId() so the project's resolveUserId()
        // hook gets its chance, rather than reading the raw claim.
        $userId = $this->currentUserId();

        if ($userId) {
            $auth->id = $userId;
        }

        return $userId;
    }

    /**
     * GET /auth/me
     *
     * The identity behind the current token.
     */
    function validateToken() {
        $auth = $this->auth();

        return [
            'uuid'       => $this->currentUserId(),
            'userId'     => $this->currentUserId(),
            'ssoUserId'  => $this->currentSsoUserId(),
            'email'      => $auth->email,
            'name'       => $auth->name,
            'image'      => $auth->image,
            'status'     => 'active',
            'source'     => $auth->type,
            'roles'      => $auth->roles ?? [],
            'expiration' => $auth->exp,
            'duration'   => $auth->duration,

            // Do NOT return sensitive information like the access or refresh
            // token, password hash or MFA keys. The caller already holds its
            // token; echoing it back puts a live credential into logs.
        ];
    }

    /**
     * GET /auth/roles
     *
     * The caller's own roles and permissions, as this application sees them
     * after normalisation.
     */
    function getRoles() {
        return [
            'type'        => $this->callerType(),
            'roles'       => $this->roleNames(),
            'permissions' => $this->permissionNames(),
            'superadmin'  => $this->isSuperadmin(),
        ];
    }
}
