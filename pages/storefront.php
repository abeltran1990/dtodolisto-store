<?php
// Version 2.0
//
// The customer storefront page (pages/storefront.html), served at / through the router so that a
// router gate (routes.php, STOREFRONT_GATE_PASSWORD) can sit in front of it. A static file is
// answered by Apache before the router runs, so it could not be gated. The file lives outside
// public/, so it is reachable only through the route GET:: (routes.php).
//
// The page uses absolute URLs ('/assets/...', '/api/storefront/...'), so it works from any path.

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

$_storefrontFile = _CFG_BASEDIR . '/pages/storefront.html';
if (!is_file($_storefrontFile)) {
    http_response_code(404);
    exit;
}

header('Content-Type: text/html; charset=UTF-8');
// The page changes while the client reviews it, and a gated page must not sit in a shared cache.
header('Cache-Control: no-cache, private');
if (!defined('_CFG_ENVIRONMENT') || _CFG_ENVIRONMENT !== 'production') {
    header('X-Robots-Tag: noindex, nofollow'); // a UAT copy must not be indexed
}

readfile($_storefrontFile);
