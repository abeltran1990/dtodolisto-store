<?php

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

/*
 * Routes, grouped by ROUTE CLASS. The class decides who may call a route; see
 * modules/router/router.md.
 *
 *   $routes = [
 *       '<class>' => [
 *           'type'   => 'json',              // optional - see below
 *           'routes' => [ 'METHOD::path' => 'file.php::Class->method()', ... ],
 *       ],
 *   ];
 *
 * Classes: public, protected, restricted, application, sdk, private. Every
 * class is optional. The template uses public, protected and private; add the
 * others only when the project has a third-party embed surface.
 *
 * ORDER HERE DOES NOT MATTER between classes. The router always tries them in
 * its own fixed order, strictest first (Router::ROUTE_CLASSES). Within a class
 * it does: a literal segment must come before a :param in the same position.
 *
 * Give every route a method prefix (GET::, POST::, ...). A route without one
 * matches any method, and its policy key gets ambiguous.
 *
 * 'type' is the class's default response type: json, text, html, none or
 * void. A destination prefix overrides it for one route ('none::...').
 *
 * Every private route needs an entry in AppAuthorization::routePolicy()
 * (_CFG_PRIVATE_ROUTES_REQUIRE_POLICY). tests/route-classes.php checks that
 * the two match.
 */
/*
 * UAT / pre-launch gate for the customer storefront. STOREFRONT_GATE_PASSWORD (environment, read in
 * configuration.php) turns it on: the storefront page and its API then answer a password form until
 * the browser has entered it (modules/router/gate.php: cookie for 12 hours, wrong tries are counted
 * and answered 429). Unset or empty = no gate (local development, production launch). The CMS is not
 * gated here: it has its own staff sign-in. Not meant for secrets: a shared password for a review.
 *
 * Every storefront route must be in this list, or the API stays open next to a gated page. Keep it in
 * step with the storefront routes below. The password must not be all digits (PHP would turn it into
 * an integer array key, and the router refuses that).
 */
$_storefrontGate = [];
$_storefrontGatePassword = defined('_ENV_STOREFRONT_GATE_PASSWORD') ? trim((string) _ENV_STOREFRONT_GATE_PASSWORD) : '';
if ($_storefrontGatePassword !== '') {
	if (ctype_digit($_storefrontGatePassword)) {
		throw new InvalidArgumentException('STOREFRONT_GATE_PASSWORD must contain at least one non-digit character.');
	}
	$_storefrontGate[$_storefrontGatePassword] = [
		'GET::',
		'GET::api/storefront/bootstrap',
		'POST::api/storefront/orders',
		'GET::api/storefront/orders/:uuid',
		'POST::api/storefront/orders/:uuid/cancel',
		'POST::api/storefront/orders/:uuid/change',
	];
}
unset($_storefrontGatePassword);

$routes = [

	// Public routes
	'public' => [
		'type'   => 'json',
		// Router 3.5.0 (modules/router/router.md). gates: password => the routes it
		// opens; they answer a password form until it is entered. Light protection,
		// changed by changing it here. limits: routes that check credentials; each
		// 401 counts against the caller, and too many answer 429 (modules/attempts.php).
		'gates'  => [
			'landing-docs' => ['GET::instructions'],
		] + $_storefrontGate,
		'limits' => [
			'POST::apikey/token',
			'POST::api/cms/auth/login',
			'POST::api/cms/auth/verify-device',
		],
		'routes' => [

			'POST::apikey/token'									=> 'text::modules/authentication.php::Auth->getApiToken()',
			'GET::token-exchange'									=> 'none::modules/authentication.php::Auth->exchangeSSOToken()',
			'POST::token-refresh'									=> 'modules/authentication.php::Auth->refreshSSOToken()',

			// Public on purpose: logout must work when the session is already broken.
			'POST::auth/logout'										=> 'modules/authentication.php::Auth->logout()',

			'GET::test'												=> 'none::pages/test.php',
			// Protected by the 'landing-docs' gate above
			'GET::instructions'										=> 'none::pages/instructions.php',

			// Customer storefront page (pages/storefront.html): the base route /. Served here so the gate
			// above can cover it. Derived storefront data comes from the API routes below (/api/storefront/...).
			'GET::'											=> 'none::pages/storefront.php',

			// Staff CMS page (pages/administrativo.html): /administrativo and any path below it. The page
			// handles its own sections in the browser. It has its own staff sign-in, so it is not gated.
			'GET::administrativo'									=> 'none::pages/administrativo.php',
			'GET::administrativo/:path*'							=> 'none::pages/administrativo.php',

			// All JSON routes of the app live under /api. The framework's own routes (apikey/*, auth/*,
			// token-*, admin/*) stay at the root: the shared modules name them (Auth::NO_BOOTSTRAP_ROUTES, SSO redirects).

			// Customer storefront (D' Todo Listo). Public: no policy entry needed.
			// Phone-checked order access; a wrong phone answers the same 404 as an unknown order.
			'GET::api/storefront/bootstrap'								=> 'controllers/storefront.php::StorefrontController->bootstrap()',
			'POST::api/storefront/orders'								=> 'controllers/storefront.php::StorefrontController->createOrder()',
			'GET::api/storefront/orders/:uuid'							=> 'controllers/storefront.php::StorefrontController->getOrder(:uuid)',
			'POST::api/storefront/orders/:uuid/cancel'					=> 'controllers/storefront.php::StorefrontController->cancelOrder(:uuid)',
			'POST::api/storefront/orders/:uuid/change'					=> 'controllers/storefront.php::StorefrontController->answerChange(:uuid)',

				// Store staff CMS sign-in: public, like Piensaenarroz (login, logout, recover, reset).
				'POST::api/cms/auth/login'									=> 'controllers/cms-auth.php::CmsAuthController->login()',
					'POST::api/cms/auth/verify-device'							=> 'controllers/cms-auth.php::CmsAuthController->verifyDevice()',
				'POST::api/cms/auth/logout'									=> 'controllers/cms-auth.php::CmsAuthController->logout()',
				'POST::api/cms/auth/recover'								=> 'controllers/cms-auth.php::CmsAuthController->recover()',
				'POST::api/cms/auth/reset'									=> 'controllers/cms-auth.php::CmsAuthController->reset()',

		],
	],

	// Protected routes - NO authentication; the source IP is the ONLY gate
	// (_CFG_ALLOWED_PROTECTED_IPS, CIDR-aware). Operator and cron jobs only. A
	// route that needs to know WHO is calling, or a role, does not belong here -
	// it is a private route with a routePolicy() entry.
	'protected' => [
		'type'   => 'json',
		'routes' => [

			// Returns a freshly generated random secret string. Touches no data.
			'GET::apikey/key'										=> 'modules/crypto.php::generateRandomKey()',
			// Decodes a JWT supplied in the body and reports whether it is valid.
			// Diagnostic; grants nothing. POST only, so the token is never in a URL.
			'POST::apikey/check-token'								=> 'modules/authentication.php::Auth->checkValidToken()',

			// Writes db/schema.sql and a dated copy (shared base route).
			'GET::admin/backup-schema'								=> 'modules/schema.php::Schema->backup()',

			// Database migrations in db/migrations (shared base routes). The POSTs
			// need the header X-Migrate-Database: <database name>.
			'GET::admin/migrations'									=> 'modules/migrations.php::Migrations->status()',
			'POST::admin/migrations'								=> 'modules/migrations.php::Migrations->apply()',
			'POST::admin/migrations/baseline/:file'					=> 'modules/migrations.php::Migrations->baseline(:file)',

			// What the app needs to run, as ok / degraded / fail (shared base route).
			'GET::admin/health'										=> 'modules/health.php::Health->check()',

		],
	],

	// Private routes - a valid token, plus the route's routePolicy() entry.
	'private' => [
		'type'   => 'json',
		'routes' => [

			'GET::auth/me'											=> 'controllers/authorization.php::AppAuthorization->validateToken()',
			'GET::auth/roles'										=> 'controllers/authorization.php::AppAuthorization->getRoles()',

			// ---- API keys (superadmin) ---------------------------------------
			// Minting an integration credential needs to know WHO did it, so
			// these are private, not protected. POST-only: the body carries
			// credentials.
			'POST::apikey/add'										=> 'modules/authentication.php::Auth->createApiKey()',
			'POST::apikey/reset'									=> 'modules/authentication.php::Auth->resetApiKey()',
			// Disable a key and revoke every token minted from it.
			'POST::apikey/revoke'									=> 'modules/authentication.php::Auth->revokeApiKey()',

				// ---- Store staff CMS (token from cms/auth/login; store scope in the controllers) ----
				'GET::api/cms/auth/me'										=> 'controllers/cms-auth.php::CmsAuthController->me()',
				'GET::api/cms/bootstrap'									=> 'controllers/cms-read.php::CmsReadController->bootstrap()',
				'GET::api/cms/orders'										=> 'controllers/cms-read.php::CmsReadController->orders()',
				'GET::api/cms/reports'										=> 'controllers/cms-read.php::CmsReadController->reports()',
				'POST::api/cms/orders/:id/status'							=> 'controllers/cms-orders.php::CmsOrdersController->orderStatus(:id)',
				'POST::api/cms/orders/:id/items'							=> 'controllers/cms-orders.php::CmsOrdersController->orderItems(:id)',
				'POST::api/cms/sweep/start'									=> 'controllers/cms-orders.php::CmsOrdersController->sweepStart()',
				'POST::api/cms/sweep/mark'									=> 'controllers/cms-orders.php::CmsOrdersController->sweepMark()',
				'POST::api/cms/sweep/finish'								=> 'controllers/cms-orders.php::CmsOrdersController->sweepFinish()',
				'POST::api/cms/products'									=> 'controllers/cms-catalog.php::CmsCatalogController->productSave()',
				'POST::api/cms/products/:id'								=> 'controllers/cms-catalog.php::CmsCatalogController->productSave(:id)',
				'POST::api/cms/products/:id/retire'							=> 'controllers/cms-catalog.php::CmsCatalogController->productRetire(:id)',
				'POST::api/cms/store-products'								=> 'controllers/cms-catalog.php::CmsCatalogController->storeProduct()',
				'POST::api/cms/store-options'								=> 'controllers/cms-catalog.php::CmsCatalogController->storeOption()',
				'POST::api/cms/closures'									=> 'controllers/cms-catalog.php::CmsCatalogController->closureSave()',
				'POST::api/cms/closures/:id/delete'							=> 'controllers/cms-catalog.php::CmsCatalogController->closureDelete(:id)',
				'POST::api/cms/store-settings'								=> 'controllers/cms-catalog.php::CmsCatalogController->storeSave()',
				'GET::api/cms/categories'									=> 'controllers/cms-categories.php::CmsCategoriesController->listAll()',
				'POST::api/cms/categories'								=> 'controllers/cms-categories.php::CmsCategoriesController->create()',
				'POST::api/cms/categories/:id'							=> 'controllers/cms-categories.php::CmsCategoriesController->update(:id)',
				'POST::api/cms/categories/:id/delete'				=> 'controllers/cms-categories.php::CmsCategoriesController->remove(:id)',
				'GET::api/cms/users'									=> 'controllers/cms-users.php::CmsUsersController->listAll()',
				'POST::api/cms/users'								=> 'controllers/cms-users.php::CmsUsersController->create()',
				'POST::api/cms/users/:id'							=> 'controllers/cms-users.php::CmsUsersController->update(:id)',
				'POST::api/cms/users/:id/reset-secret'				=> 'controllers/cms-users.php::CmsUsersController->resetSecret(:id)',
				'GET::api/cms/devices/pending'						=> 'controllers/cms-devices.php::CmsDevicesController->pending()',
				'POST::api/cms/devices/:id/reject'					=> 'controllers/cms-devices.php::CmsDevicesController->reject(:id)',
				'POST::api/cms/promotions'									=> 'controllers/cms-promos.php::CmsPromoController->promoSave()',
				'POST::api/cms/promotions/copy'								=> 'controllers/cms-promos.php::CmsPromoController->promoCopy()',
				'POST::api/cms/promotions/add-stores'						=> 'controllers/cms-promos.php::CmsPromoController->promoAddStores()',
				'POST::api/cms/promotions/:id/toggle'						=> 'controllers/cms-promos.php::CmsPromoController->promoToggle(:id)',
				'POST::api/cms/banners'										=> 'controllers/cms-promos.php::CmsPromoController->bannerSave()',
				'POST::api/cms/banners/copy'								=> 'controllers/cms-promos.php::CmsPromoController->bannerCopy()',
				'POST::api/cms/banners/add-stores'							=> 'controllers/cms-promos.php::CmsPromoController->bannerAddStores()',
				'POST::api/cms/banners/:id/delete'							=> 'controllers/cms-promos.php::CmsPromoController->bannerDelete(:id)',
				'POST::api/cms/catalog/copy'								=> 'controllers/cms-promos.php::CmsPromoController->catalogCopy()',

		],
	],

];

?>
