<?php
// Version 1.0
//
// The staff CMS page (pages/administrativo.html), served at /administrativo and at every path
// below it (routes.php). The file lives outside public/, so it is reachable only through those
// routes. The page uses absolute URLs ('/assets/...', '/api/cms/...'), so it works from any
// /administrativo/... path. Not gated here: the CMS has its own staff sign-in.

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

$_cmsFile = _CFG_BASEDIR . '/pages/administrativo.html';
if (!is_file($_cmsFile)) {
    http_response_code(404);
    exit;
}

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow'); // a staff page is never indexed

readfile($_cmsFile);
