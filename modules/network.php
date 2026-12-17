<?php
// Version 1.0.0
//
// Network helpers: CIDR matching and the client IP behind trusted proxies.
// ipInRange(), ipInAnyRange(), getIp(). Moved out of functions.php 2026-10-24
// unchanged; functions.php still loads this file. getIp() reads
// _CFG_TRUSTED_PROXIES when it is defined.

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

/**
 * Whether an IP falls within a CIDR range, or equals a bare address.
 *
 * Compared as packed binary (inet_pton), so '::1' and '0:0:0:0:0:0:0:1' match
 * and IPv4 never matches an IPv6 range. Anything malformed is a non-match.
 *
 * @param  string $ip
 * @param  string $range e.g. '10.0.0.0/8', '2400:cb00::/32' or '203.0.113.7'
 * @return bool
 */
function ipInRange($ip, $range) {
    $range = trim((string)$range);
    $bits  = null;

    if (strpos($range, '/') !== false) {
        list($range, $bits) = explode('/', $range, 2);
        if (!ctype_digit($bits)) {
            return false;
        }
        $bits = (int)$bits;
    }

    $ipBin    = @inet_pton(trim((string)$ip));
    $rangeBin = @inet_pton($range);

    if ($ipBin === false || $rangeBin === false || strlen($ipBin) !== strlen($rangeBin)) {
        return false;
    }

    if ($bits === null) {
        return $ipBin === $rangeBin;
    }
    if ($bits > strlen($ipBin) * 8) {
        return false;
    }

    $bytes = intdiv($bits, 8);
    if (substr($ipBin, 0, $bytes) !== substr($rangeBin, 0, $bytes)) {
        return false;
    }

    $rem = $bits % 8;
    if ($rem === 0) {
        return true;
    }

    $mask = chr((0xFF << (8 - $rem)) & 0xFF);
    return ($ipBin[$bytes] & $mask) === ($rangeBin[$bytes] & $mask);
}

/**
 * @param  string $ip
 * @param  array  $ranges CIDR ranges and/or bare addresses
 * @return bool
 */
function ipInAnyRange($ip, $ranges) {
    foreach ((array)$ranges as $range) {
        if (ipInRange($ip, $range)) {
            return true;
        }
    }
    return false;
}

/**
 * The client's IP address.
 *
 * REMOTE_ADDR is the only value the client cannot choose - it is the peer of
 * the TCP connection. X-Forwarded-For is honoured ONLY when that peer is one of
 * our own proxies, listed in _CFG_TRUSTED_PROXIES.
 *
 * This used to read HTTP_CLIENT_IP and X-Forwarded-For (and four other
 * client-settable headers) BEFORE REMOTE_ADDR, from anyone. Every IP gate in
 * the system rests on this function - _CFG_ALLOWED_PROTECTED_IPS, which is the only
 * thing guarding the admin/apikey routes, and the per-app IP allowlists in
 * sdk_AllowedOrigins - so sending `X-Forwarded-For: <an allowlisted IP>` passed
 * all of them.
 *
 * With proxies configured, the X-Forwarded-For chain is walked RIGHT TO LEFT:
 * each trusted proxy appends the address it received from, so the rightmost
 * entries are the ones our own infrastructure wrote. The first hop that is not
 * a trusted proxy is the client. Everything to its left was supplied by the
 * client and is ignored.
 *
 * Returns '?' when no usable address exists, which matches no allowlist.
 *
 * @return string
 */
function getIp() {
    $remote = isset($_SERVER['REMOTE_ADDR']) ? trim($_SERVER['REMOTE_ADDR']) : '';

    if (filter_var($remote, FILTER_VALIDATE_IP) === false) {
        return '?';
    }

    $proxies = defined('_CFG_TRUSTED_PROXIES') ? _CFG_TRUSTED_PROXIES : [];

    // Direct connection, or a peer we do not run: its own address is the answer.
    if (!$proxies || !ipInAnyRange($remote, $proxies) || empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return $remote;
    }

    $hops   = array_reverse(array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])));
    $client = $remote;

    foreach ($hops as $hop) {
        // A malformed entry where our own proxy should have written an address
        // means the chain cannot be trusted at all - and falling back to the
        // proxy's own address would let the request pass as the proxy.
        if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
            return '?';
        }

        $client = $hop;

        if (!ipInAnyRange($hop, $proxies)) {
            break;
        }
    }

    return $client;
}
