<!--
    modules/email - Version 2.1.0
-->
# Email module

Every outgoing email goes through `modules/email/email.php`. It is a shared
module (see `modules/SHARED.md`), loaded by `functions.php`, so it is always
available.

```
modules/email/
  email.php          the gateway: Email, EmailSender, EmailAudience, EmailException
  email.md           this file
  drivers/
    hermes.php       Hermes (api.emails.debrain.cloud) - the default; templates live in Hermes
    mandrill.php     Mailchimp Transactional (formerly Mandrill) - a message composed here
    smtp.php         this server: SMTP through PHPMailer if installed, else PHP mail()
    mailchimp.php    Mailchimp Marketing audiences - adds/updates contacts, sends nothing
```

Drivers are loaded only when first used.

## Sending

```php
// Hermes (the default driver, or whatever _CFG_EMAIL_DRIVER names)
Email::send([
    'campaign' => _CFG_OTS_EMAILCAMPAIGN,
    'template' => _CFG_OTS_EMAILTEMPLATE,
    'to'       => $email,
    'data'     => ['url' => $url],          // the template's fields
]);

// A message composed here, through Mandrill or this server
Email::send([
    'to' => $email, 'toName' => $name,
    'from' => 'noreply@example.com', 'fromName' => 'Example',   // default _CFG_EMAIL_FROM(_NAME)
    'replyTo' => 'help@example.com',
    'subject' => 'Your link', 'html' => $html, 'text' => $text,
], 'smtp');                                                      // or 'mandrill'
```

`send()` returns the service's answer as a string (the response body; for SMTP
the Message-ID) and throws on failure: an `EmailException` with a 4xx code for
a bad message, 5xx when the driver is not configured or the service refused,
or the HTTP client's own exception.

## Audiences

```php
Email::addContact([
    'email'     => $email,
    'fields'    => ['FNAME' => $firstName],
    'tags'      => ['Spring promo'],
    'interests' => ['abc123' => true],
], 'mailchimp');
```

A new contact is subscribed; an existing one is updated and keeps its status
unless `status` is given.

## Configuration

| Constant (env fallback) | Driver | Default |
|---|---|---|
| `_CFG_EMAIL_DRIVER` | gateway | `hermes` |
| `_CFG_EMAIL_FROM`, `_CFG_EMAIL_FROM_NAME` | mandrill, smtp | - |
| `_ENV_HERMES_API_KEY`, `_ENV_HERMES_API_SECRET` (`HERMES_API_KEY`, `HERMES_API_SECRET`) | hermes | - |
| `_CFG_HERMES_URL` | hermes | `https://api.emails.debrain.cloud` |
| `_ENV_MANDRILL_API_KEY` (`MANDRILL_API_KEY`) | mandrill | - |
| `_CFG_MANDRILL_URL` | mandrill | `https://mandrillapp.com/api/1.0/` |
| `_CFG_SMTP_HOST`, `_CFG_SMTP_PORT`, `_CFG_SMTP_SECURE` | smtp | `localhost`, `25`, none |
| `_ENV_SMTP_USER`, `_ENV_SMTP_PASSWORD` (`SMTP_USER`, `SMTP_PASSWORD`) | smtp | no auth |
| `_ENV_MAILCHIMP_API_KEY` (`MAILCHIMP_API_KEY`) | mailchimp | - |
| `_CFG_MAILCHIMP_AUDIENCE`, `_CFG_MAILCHIMP_URL` | mailchimp | -, from the key's data center |

A constant wins when it is defined and not empty; otherwise the environment
variable is read.

The smtp driver uses PHPMailer only if `phpmailer/phpmailer` is installed
through Composer. Without it, it calls PHP `mail()`, which hands the message to
the server's sendmail/MTA (on Windows, the `SMTP` settings in php.ini).

## Adding a service

- **Used by more than one project:** add `drivers/{name}.php` defining
  `{Name}EmailDriver`, implementing `EmailSender` (and/or `EmailAudience`).
  Give it a `// Version 1.0.0` line, add its row to `modules/SHARED.md`, and copy
  it to every project. `Email::send($message, '{name}')` finds it.
- **Used by one project only:** keep the class in that project and register it:
  `Email::register('acme', AcmeEmailDriver::class);`. Never put a project-only
  driver in `drivers/`.

Rules for drivers are the shared-module rules: configuration only through
`_CFG_*` / `_ENV_*` with `Email::config()`, no project vocabulary, never log a
key or a token.
