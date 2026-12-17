<?php
// Version 1.0.0 - Mailchimp Marketing audiences: addContact(); replaces MCSendContact() from modules/email.php 1.0, without that function's campaign-specific tags and default fields
//
// This is an audience (a mailing list), not a sender: Email::addContact(), not
// Email::send(). Single transactional emails go through the mandrill driver.
//
// Configuration:
//   _ENV_MAILCHIMP_API_KEY    (or env MAILCHIMP_API_KEY), e.g. abc123-us21
//   _CFG_MAILCHIMP_AUDIENCE   the audience (list) id, unless the contact names one
//   _CFG_MAILCHIMP_URL        default https://{dc}.api.mailchimp.com/3.0/, dc taken from the key

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

use GuzzleHttp\Client;

class MailchimpEmailDriver implements EmailAudience {

    /**
     * Adds a contact to an audience, or updates it if it is already there.
     *
     * $contact: email (required); fields (merge fields, e.g. ['FNAME' => 'Ana']);
     * tags (names); interests (group id => true/false); status (a new contact
     * defaults to subscribed; an existing one keeps its own unless this is
     * set); audience (default _CFG_MAILCHIMP_AUDIENCE).
     *
     * @return string Mailchimp's response body: the member
     */
    public function addContact(array $contact) {
        $email = Email::requireAddress($contact['email'] ?? null, 'email');

        $key = Email::config('_ENV_MAILCHIMP_API_KEY', 'MAILCHIMP_API_KEY');
        $audience = $contact['audience'] ?? Email::config('_CFG_MAILCHIMP_AUDIENCE');
        if (!$key || !$audience) {
            throw new EmailException('Mailchimp is not configured (MAILCHIMP_API_KEY, _CFG_MAILCHIMP_AUDIENCE)', 500);
        }
        $dc = substr(strrchr($key, '-') ?: '-us1', 1);
        $url = rtrim(Email::config('_CFG_MAILCHIMP_URL', null, "https://{$dc}.api.mailchimp.com/3.0/"), '/') . '/';

        // An existing contact keeps its status unless the caller sets one, so an
        // update never resubscribes someone who unsubscribed
        $member = [
            'email_address' => $email,
            'status_if_new' => $contact['status'] ?? 'subscribed',
        ];
        if (isset($contact['status'])) {
            $member['status'] = $contact['status'];
        }
        if (!empty($contact['fields'])) {
            $member['merge_fields'] = $contact['fields'];
        }
        if (!empty($contact['interests'])) {
            $member['interests'] = $contact['interests'];
        }

        // PUT on the member's hash creates or updates in one call
        $client = new Client();
        $memberUrl = $url . 'lists/' . rawurlencode($audience) . '/members/' . md5(strtolower($email));
        $response = $client->request('PUT', $memberUrl, [
            'auth'    => ['anystring', $key],
            'timeout' => 30,
            'json'    => $member,
        ]);
        $result = $response->getBody()->getContents();

        // Tags are not set by PUT on the member; adding them is a separate call
        if (!empty($contact['tags'])) {
            $client->request('POST', $memberUrl . '/tags', [
                'auth'    => ['anystring', $key],
                'timeout' => 30,
                'json'    => ['tags' => array_map(function ($tag) {
                    return ['name' => $tag, 'status' => 'active'];
                }, array_values($contact['tags']))],
            ]);
        }

        return $result;
    }
}
