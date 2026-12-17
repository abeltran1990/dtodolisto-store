<?php
// Version 2.1.0 - sendHermesEmail() removed: call Email::send() (hermes driver). 2.0.0 the gateway for every outgoing email: Email::send() picks a driver from modules/email/drivers/ (hermes, mandrill, smtp) or one a project registers; Email::addContact() for audience services (mailchimp). 1.0 was loose Mandrill/Mailchimp functions in modules/email.php
//
// Usage (see modules/email/email.md):
//
//   Email::send(['campaign' => 'c', 'template' => 't', 'to' => 'a@b.com', 'data' => [...]]);     // default driver: hermes
//   Email::send(['to' => 'a@b.com', 'subject' => 'Hi', 'html' => '<p>Hi</p>'], 'smtp');
//   Email::addContact(['email' => 'a@b.com', 'fields' => ['FNAME' => 'Ana']], 'mailchimp');
//
// Configuration: _CFG_EMAIL_DRIVER (default 'hermes'), _CFG_EMAIL_FROM and
// _CFG_EMAIL_FROM_NAME (default sender for drivers that take one), plus each
// driver's own constants, listed at the top of its file.

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

/**
 * A service that delivers a single email.
 *
 * $message keys (each driver reads the ones it needs and rejects a message
 * that lacks what it requires):
 *   to, toName                 recipient
 *   from, fromName, replyTo    sender; drivers fall back to _CFG_EMAIL_FROM(_NAME)
 *   subject, html, text        a message composed here
 *   campaign, template, data   a message composed by the service from its own template (hermes)
 *
 * send() returns what the service answered, as a string to log or store: the
 * response body for an API, the Message-ID for SMTP. It throws on failure.
 */
interface EmailSender {
    public function send(array $message);
}

/**
 * A service that keeps a list of contacts (an audience), rather than sending
 * one message.
 *
 * $contact keys: email (required), fields (merge fields), tags, interests,
 * status. Returns the service's answer as a string; throws on failure.
 */
interface EmailAudience {
    public function addContact(array $contact);
}

class EmailException extends Exception {}

class Email {

    // Drivers a project added with register(), by name
    private static $registered = [];
    // Drivers already built, by name
    private static $instances = [];

    /**
     * Sends one email through a driver: $driver, else _CFG_EMAIL_DRIVER, else hermes.
     */
    public static function send(array $message, $driver = null) {
        $name = $driver ?: (defined('_CFG_EMAIL_DRIVER') ? _CFG_EMAIL_DRIVER : 'hermes');
        $service = self::driver($name);
        if (!$service instanceof EmailSender) {
            throw new EmailException("Email driver '{$name}' does not send messages", 500);
        }
        return $service->send($message);
    }

    /**
     * Adds or updates a contact in an audience service (default mailchimp).
     */
    public static function addContact(array $contact, $driver = 'mailchimp') {
        $service = self::driver($driver);
        if (!$service instanceof EmailAudience) {
            throw new EmailException("Email driver '{$driver}' does not keep contacts", 500);
        }
        return $service->addContact($contact);
    }

    /**
     * Adds a driver that is not in modules/email/drivers/ - a service only one
     * project uses - or replaces one that is. $driver is a class name or an
     * object implementing EmailSender and/or EmailAudience.
     */
    public static function register($name, $driver) {
        self::$registered[$name] = $driver;
        unset(self::$instances[$name]);
    }

    /**
     * The driver object for $name. A shared driver lives in
     * modules/email/drivers/{name}.php and defines the class {Name}EmailDriver.
     */
    public static function driver($name) {
        if (isset(self::$instances[$name])) {
            return self::$instances[$name];
        }

        if (isset(self::$registered[$name])) {
            $driver = self::$registered[$name];
            return self::$instances[$name] = is_object($driver) ? $driver : new $driver();
        }

        if (!preg_match('/^[a-z0-9_]+$/', $name) || !is_file($file = __DIR__ . "/drivers/{$name}.php")) {
            throw new EmailException("Unknown email driver '{$name}'", 500);
        }
        require_once $file;
        $class = ucfirst($name) . 'EmailDriver';
        return self::$instances[$name] = new $class();
    }

    /**
     * Reads a setting: the constant when it is defined and not empty, else
     * the environment variable, else $default.
     */
    public static function config($constant, $env = null, $default = null) {
        if (defined($constant) && (string)constant($constant) !== '') {
            return constant($constant);
        }
        if ($env !== null && ($value = getenv($env)) !== false && $value !== '') {
            return $value;
        }
        return $default;
    }

    /**
     * A message's sender, with the module default filled in.
     */
    public static function sender(array $message) {
        return [
            $message['from'] ?? self::config('_CFG_EMAIL_FROM'),
            $message['fromName'] ?? self::config('_CFG_EMAIL_FROM_NAME', null, ''),
        ];
    }

    /**
     * Throws unless $address is one valid email address. Also keeps CR/LF out
     * of anything that ends up in a header.
     */
    public static function requireAddress($address, $what = 'to') {
        if (!is_string($address) || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
            throw new EmailException("Email '{$what}' address is missing or invalid", 400);
        }
        return $address;
    }
}
