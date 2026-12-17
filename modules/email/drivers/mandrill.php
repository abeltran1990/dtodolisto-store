<?php
// Version 1.0.0 - Mailchimp Transactional (formerly Mandrill): send() and ping(); replaces MAAPI(), MAPing() and MASend() from modules/email.php 1.0
//
// Configuration:
//   _ENV_MANDRILL_API_KEY   (or env MANDRILL_API_KEY)
//   _CFG_MANDRILL_URL       default https://mandrillapp.com/api/1.0/

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

use GuzzleHttp\Client;

class MandrillEmailDriver implements EmailSender {

    /**
     * Sends a message composed here: to, subject and html and/or text;
     * from defaults to _CFG_EMAIL_FROM.
     *
     * @return string Mandrill's response body: one result per recipient, with
     *                status sent, queued, scheduled, rejected or invalid
     */
    public function send(array $message) {
        $to = ['email' => Email::requireAddress($message['to'] ?? null), 'type' => 'to'];
        if (!empty($message['toName'])) {
            $to['name'] = $message['toName'];
        }
        list($from, $fromName) = Email::sender($message);

        if (empty($message['html']) && empty($message['text'])) {
            throw new EmailException('Mandrill needs html or text', 400);
        }

        $body = [
            'subject'    => (string)($message['subject'] ?? ''),
            'from_email' => Email::requireAddress($from, 'from'),
            'from_name'  => $fromName,
            'to'         => [$to],
        ];
        if (!empty($message['html'])) {
            $body['html'] = $message['html'];
        }
        if (!empty($message['text'])) {
            $body['text'] = $message['text'];
        }
        if (!empty($message['replyTo'])) {
            $body['headers'] = ['Reply-To' => Email::requireAddress($message['replyTo'], 'replyTo')];
        }

        $result = $this->call('messages/send', ['message' => $body]);

        // A refused recipient still comes back as 200
        $answer = json_decode($result, true);
        $status = $answer[0]['status'] ?? null;
        if ($status === 'rejected' || $status === 'invalid') {
            throw new EmailException("Mandrill {$status} the message: " . ($answer[0]['reject_reason'] ?? 'no reason given'), 502);
        }

        return $result;
    }

    /**
     * Checks that the API key works. Mandrill answers "PONG!".
     */
    public function ping() {
        return $this->call('users/ping', []);
    }

    private function call($endpoint, array $request) {
        $key = Email::config('_ENV_MANDRILL_API_KEY', 'MANDRILL_API_KEY');
        if (!$key) {
            throw new EmailException('Mandrill is not configured (MANDRILL_API_KEY)', 500);
        }
        $url = rtrim(Email::config('_CFG_MANDRILL_URL', null, 'https://mandrillapp.com/api/1.0/'), '/') . '/';

        $request['key'] = $key;

        $client = new Client();
        $response = $client->request('POST', $url . $endpoint, [
            'timeout' => 60,
            'json'    => $request,
        ]);

        return $response->getBody()->getContents();
    }
}
