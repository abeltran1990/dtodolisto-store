<?php
// Version 1.0.0 - Hermes (api.emails.debrain.cloud), the default email driver; the sendHermesEmail() body from ShortURL's functions.php 2.7.0
//
// Hermes composes the email from its own campaign and template, so a message
// carries campaign, template, to and data (the template's fields) rather than
// a subject and body.
//
// Configuration:
//   _ENV_HERMES_API_KEY / _ENV_HERMES_API_SECRET   (or env HERMES_API_KEY / HERMES_API_SECRET)
//   _CFG_HERMES_URL                                default https://api.emails.debrain.cloud

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

use GuzzleHttp\Client;

class HermesEmailDriver implements EmailSender {

    /**
     * @return string Hermes' response body (JSON)
     */
    public function send(array $message) {
        foreach (['campaign', 'template'] as $field) {
            if (empty($message[$field])) {
                throw new EmailException("Hermes needs a {$field}", 400);
            }
        }
        $email = Email::requireAddress($message['to'] ?? null);

        $key    = Email::config('_ENV_HERMES_API_KEY', 'HERMES_API_KEY');
        $secret = Email::config('_ENV_HERMES_API_SECRET', 'HERMES_API_SECRET');
        if (!$key || !$secret) {
            throw new EmailException('Hermes is not configured (HERMES_API_KEY / HERMES_API_SECRET)', 500);
        }
        $url = rtrim(Email::config('_CFG_HERMES_URL', null, 'https://api.emails.debrain.cloud'), '/');

        $client = new Client();

        $response = $client->request('POST', $url . '/apikey/token', [
            'verify' => false,
            'form_params' => [
                'key' => $key,
                'secret' => $secret
            ]
        ]);

        $token = $response->getBody()->getContents();

        if(!$token) {
            throw new EmailException("Error, token not generated correctly", 400);
        }

        $data = $message['data'] ?? [];
        $data["campaign"] = $message['campaign'];
        $data["template"] = $message['template'];
        $data["email"] = $email;

        $response = $client->request('POST', $url . '/send', [
            'verify' => false,
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer '.$token
            ],
            'form_params' => $data
        ]);

        return $response->getBody()->getContents();
    }
}
