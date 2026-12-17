<?php
// Version 1.2.0 - db must be writable in development only
//
// Health check, a base route in every project (modules/SHARED.md):
//
//     'GET::admin/health' => 'modules/health.php::Health->check()',
//
// A project with checks of its own extends the class and points the route at
// it instead (controllers/health.php -> AppHealth extends Health):
//
//   projectChecks()  more checks, by name, in the same {status, ...} shape;
//                    they count toward the overall status like the base ones
//   advisories()     settings this code cannot see (the web server, DNS,
//                    certificates, other systems), as short instructions for a
//                    person to check by hand. Reported, never part of status.
//
// declared in the PROTECTED route class: the router admits a caller on the IP
// allowlist (_CFG_ALLOWED_PROTECTED_IPS), with no token. An uptime monitor
// needs its address on that list.
//
// Each check reports ok, warn or fail. Any fail answers 503 (status "fail"),
// otherwise 200 with status "degraded" when something warns, or "ok". Values
// of settings are never reported, only whether they are present.
//
// Optional settings, each read with defined():
//
//   _CFG_HEALTH_EXTENSIONS    PHP extensions this project needs beyond
//                             mysqli, openssl, curl and json, e.g. ['gd']
//   _CFG_HEALTH_WRITABLE      folders under _CFG_BASEDIR the app writes to,
//                             e.g. ['uploads', 'temp']. db is added in
//                             development only: the schema export
//                             (modules/schema.php) writes there, and nothing
//                             else does, so a deployed db/ stays read-only.
//   _CFG_HEALTH_MIN_FREE_MB   free disk space below this warns (default 1024)

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

class Health {

    const PHP_MIN        = '8.1.0';
    const EXTENSIONS     = ['mysqli', 'openssl', 'curl', 'json'];
    const CONSTANTS      = ['_CFG_BASE', '_CFG_BASEDIR', '_CFG_ENVIRONMENT', '_CFG_COOKIE_PREFIX', '_CFG_ALLOWED_PROTECTED_IPS', '_ENV_JWT_APP', '_ENV_JWT_KEY', '_ENV_JWT_LOCAL_KEY'];
    const ENVIRONMENTS   = ['development', 'staging', 'uat', 'production'];
    const MAX_CLOCK_SKEW = 30; // seconds between PHP and the database; tokens carry exact times

    /**
     * @return AppResponse
     */
    function check() {
        $checks = [
            'php'        => $this->php(),
            'extensions' => $this->extensions(),
            'config'     => $this->config(),
        ];

        $conn = null;
        $checks['database'] = $this->database($conn);
        $checks['migrations'] = $this->migrations($conn);
        if ($conn) {
            $conn->close();
        }

        $checks['writable'] = $this->writable();
        $checks['disk']     = $this->disk();
        $checks['shared']   = $this->shared();

        foreach ($this->projectChecks() as $name => $result) {
            try {
                $checks[$name] = is_callable($result) ? $result() : $result;
            } catch (Throwable $e) {
                error_log("Health check: {$name}: " . $e->getMessage());
                $checks[$name] = ['status' => 'fail', 'error' => $e->getMessage()];
            }
        }

        $statuses = array_column($checks, 'status');
        $status   = in_array('fail', $statuses, true) ? 'fail' : (in_array('warn', $statuses, true) ? 'degraded' : 'ok');

        return new AppResponse($status !== 'fail', [
            'status'      => $status,
            'environment' => defined('_CFG_ENVIRONMENT') ? _CFG_ENVIRONMENT : null,
            'time'        => gmdate('c'),
            'checks'      => $checks,
            'advisories'  => array_values($this->advisories()),
        ], $status === 'fail' ? 503 : 200);
    }

    /* ---- Hooks ------------------------------------------------------------ */

    /**
     * The project's own checks, name => result array or a callable returning
     * one. A callable that throws is reported as that check failing.
     */
    protected function projectChecks() {
        return [];
    }

    /**
     * What a person should check by hand: strings, or {topic, check} arrays.
     */
    protected function advisories() {
        return [];
    }

    /* ---- Checks ----------------------------------------------------------- */

    protected function php() {
        return [
            'status'  => version_compare(PHP_VERSION, self::PHP_MIN, '>=') ? 'ok' : 'fail',
            'version' => PHP_VERSION,
            'sapi'    => PHP_SAPI,
        ];
    }

    protected function extensions() {
        $wanted  = array_values(array_unique(array_merge(self::EXTENSIONS, defined('_CFG_HEALTH_EXTENSIONS') ? (array)_CFG_HEALTH_EXTENSIONS : [])));
        $missing = array_values(array_filter($wanted, function ($ext) { return !extension_loaded($ext); }));
        return [
            'status'   => $missing ? 'fail' : 'ok',
            'required' => $wanted,
            'missing'  => $missing,
        ];
    }

    protected function config() {
        $missing = [];
        foreach (self::CONSTANTS as $name) {
            if (!defined($name) || constant($name) === false || constant($name) === '' || constant($name) === null) {
                $missing[] = $name;
            }
        }

        $problems = [];
        if (defined('_CFG_ENVIRONMENT') && !in_array(_CFG_ENVIRONMENT, self::ENVIRONMENTS, true)) {
            $problems[] = '_CFG_ENVIRONMENT is not one of ' . implode(', ', self::ENVIRONMENTS);
        }
        // Same rule as Auth::signingKeyFor(): shorter, or equal to the SSO key,
        // and this app can neither issue nor accept its own tokens.
        if (defined('_ENV_JWT_LOCAL_KEY') && _ENV_JWT_LOCAL_KEY) {
            if (strlen(_ENV_JWT_LOCAL_KEY) < 64) {
                $problems[] = '_ENV_JWT_LOCAL_KEY is shorter than 64 characters';
            }
            if (defined('_ENV_JWT_KEY') && _ENV_JWT_KEY && hash_equals((string)_ENV_JWT_KEY, (string)_ENV_JWT_LOCAL_KEY)) {
                $problems[] = '_ENV_JWT_LOCAL_KEY is the same as _ENV_JWT_KEY';
            }
        }

        return [
            'status'   => $missing ? 'fail' : ($problems ? 'warn' : 'ok'),
            'missing'  => $missing,
            'problems' => $problems,
        ];
    }

    /**
     * Connects on its own (5 second timeout) rather than through $connObj, so
     * a database that is down is reported within seconds instead of thrown.
     * $conn is left set when it connected, so the migrations check runs.
     */
    protected function database(&$conn) {
        global $_DBCredentials;
        try {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $started = hrtime(true);
            $link = mysqli_init();
            $link->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
            $port = (isset($_DBCredentials->port) && $_DBCredentials->port) ? (int)$_DBCredentials->port : 3306;
            $link->real_connect($_DBCredentials->servername, $_DBCredentials->username, $_DBCredentials->password, $_DBCredentials->dbname, $port);
            $row = $link->query("SELECT VERSION() AS v, UNIX_TIMESTAMP() AS t")->fetch_assoc();
            $ms  = (int)round((hrtime(true) - $started) / 1e6);
            $conn = $link;

            $skew = (int)$row['t'] - time();
            return [
                'status'       => abs($skew) > self::MAX_CLOCK_SKEW ? 'warn' : 'ok',
                'server'       => $row['v'],
                'ms'           => $ms,
                'clockSkewSec' => $skew,
            ];
        } catch (Throwable $e) {
            error_log("Health check: database: " . $e->getMessage());
            return ['status' => 'fail', 'error' => $e->getMessage()];
        }
    }

    /**
     * Through $connObj, as Migrations reads it; skipped when the database
     * check could not connect.
     */
    protected function migrations($conn) {
        $module = _CFG_BASEDIR . '/modules/migrations.php';
        if (!$conn || !is_file($module)) {
            return ['status' => 'warn', 'error' => $conn ? 'modules/migrations.php is missing' : 'no database connection'];
        }
        try {
            require_once $module;
            $summary = (new Migrations())->summary();
            $status  = (!$summary['tracking'] || $summary['pending'] || $summary['changed']) ? 'warn' : 'ok';
            return ['status' => $status] + $summary;
        } catch (Throwable $e) {
            return ['status' => 'warn', 'error' => $e->getMessage()];
        }
    }

    /**
     * Folders are reported relative to _CFG_BASEDIR.
     */
    protected function writable() {
        $base    = (defined('_CFG_ENVIRONMENT') && _CFG_ENVIRONMENT === 'development') ? ['db'] : [];
        $folders = array_values(array_unique(array_merge($base, defined('_CFG_HEALTH_WRITABLE') ? (array)_CFG_HEALTH_WRITABLE : [])));
        $problems = [];
        foreach ($folders as $folder) {
            $path = _CFG_BASEDIR . '/' . trim($folder, '/');
            if (!is_dir($path)) {
                $problems[] = "{$folder} does not exist";
            } elseif (!is_writable($path)) {
                $problems[] = "{$folder} is not writable";
            }
        }
        return [
            'status'   => $problems ? 'warn' : 'ok',
            'folders'  => $folders,
            'problems' => $problems,
        ];
    }

    protected function disk() {
        $free = @disk_free_space(_CFG_BASEDIR);
        if ($free === false) {
            return ['status' => 'warn', 'error' => 'free space unknown'];
        }
        $freeMb = (int)floor($free / 1048576);
        $minMb  = defined('_CFG_HEALTH_MIN_FREE_MB') ? (int)_CFG_HEALTH_MIN_FREE_MB : 1024;
        return [
            'status' => $freeMb < $minMb ? 'warn' : 'ok',
            'freeMb' => $freeMb,
            'minMb'  => $minMb,
        ];
    }

    /**
     * The shared modules on disk against modules/SHARED.md, with the same
     * fingerprint as tests/shared-modules.php: a deploy that mixed versions
     * shows up here.
     */
    protected function shared() {
        $manifest = _CFG_BASEDIR . '/modules/SHARED.md';
        if (!is_file($manifest)) {
            return ['status' => 'warn', 'error' => 'modules/SHARED.md is missing'];
        }

        $checked  = 0;
        $mismatch = [];
        foreach (file($manifest, FILE_IGNORE_NEW_LINES) as $line) {
            if (!preg_match('#^\|\s*`([^`]+)`\s*\|\s*([0-9.]+|-)\s*\|\s*([0-9a-f]{16}|-)\s*\|#', $line, $m)) {
                continue;
            }
            $checked++;
            $file = _CFG_BASEDIR . '/' . $m[1];
            if (!is_file($file)) {
                $mismatch[] = "{$m[1]} is missing";
            } elseif (substr(hash('sha256', str_replace("\r\n", "\n", file_get_contents($file))), 0, 16) !== $m[3]) {
                $mismatch[] = "{$m[1]} differs from version {$m[2]}";
            }
        }

        return [
            'status'   => $mismatch ? 'warn' : 'ok',
            'checked'  => $checked,
            'mismatch' => $mismatch,
        ];
    }
}
