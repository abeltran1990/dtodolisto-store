<?php
// Version 1.0.0 - sends from the server this code runs on: SMTP through PHPMailer when it is installed, else PHP mail() (the local sendmail/MTA)
//
// Configuration (all optional):
//   _CFG_SMTP_HOST      default localhost        PHPMailer only
//   _CFG_SMTP_PORT      default 25               PHPMailer only
//   _CFG_SMTP_SECURE    '' (default), tls or ssl PHPMailer only
//   _ENV_SMTP_USER / _ENV_SMTP_PASSWORD  (or env SMTP_USER / SMTP_PASSWORD); no auth when empty
//   _CFG_EMAIL_FROM / _CFG_EMAIL_FROM_NAME  the sender when a message names none

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

class SmtpEmailDriver implements EmailSender {

    /**
     * Sends a message composed here: to, subject and html and/or text.
     *
     * @return string the Message-ID
     */
    public function send(array $message) {
        $to = Email::requireAddress($message['to'] ?? null);
        list($from, $fromName) = Email::sender($message);
        $from = Email::requireAddress($from, 'from');
        $replyTo = empty($message['replyTo']) ? null : Email::requireAddress($message['replyTo'], 'replyTo');

        $html = (string)($message['html'] ?? '');
        $text = (string)($message['text'] ?? '');
        if ($html === '' && $text === '') {
            throw new EmailException('SMTP needs html or text', 400);
        }

        // Header values must not carry line breaks (header injection)
        foreach ([$message['subject'] ?? '', $message['toName'] ?? '', $fromName] as $value) {
            if (preg_match('/[\r\n]/', (string)$value)) {
                throw new EmailException('Email subject and names must be a single line', 400);
            }
        }

        if (class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
            return $this->sendSmtp($message, $to, $from, $fromName, $replyTo, $html, $text);
        }
        return $this->sendMail($message, $to, $from, $fromName, $replyTo, $html, $text);
    }

    private function sendSmtp($message, $to, $from, $fromName, $replyTo, $html, $text) {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host = Email::config('_CFG_SMTP_HOST', null, 'localhost');
            $mail->Port = (int)Email::config('_CFG_SMTP_PORT', null, 25);
            $mail->SMTPSecure = Email::config('_CFG_SMTP_SECURE', null, '');
            $user = Email::config('_ENV_SMTP_USER', 'SMTP_USER');
            if ($user) {
                $mail->SMTPAuth = true;
                $mail->Username = $user;
                $mail->Password = Email::config('_ENV_SMTP_PASSWORD', 'SMTP_PASSWORD', '');
            }
            $mail->CharSet = 'UTF-8';
            $mail->setFrom($from, $fromName);
            $mail->addAddress($to, $message['toName'] ?? '');
            if ($replyTo) {
                $mail->addReplyTo($replyTo);
            }
            $mail->Subject = (string)($message['subject'] ?? '');
            if ($html !== '') {
                $mail->isHTML(true);
                $mail->Body = $html;
                $mail->AltBody = $text;
            } else {
                $mail->Body = $text;
            }
            $mail->send();
            return $mail->getLastMessageID();
        } catch (\PHPMailer\PHPMailer\Exception $e) {
            throw new EmailException('SMTP send failed: ' . $mail->ErrorInfo, 502);
        }
    }

    private function sendMail($message, $to, $from, $fromName, $replyTo, $html, $text) {
        $domain = substr(strrchr($from, '@'), 1);
        $messageId = '<' . bin2hex(random_bytes(16)) . '@' . $domain . '>';

        $headers = [
            'From' => $fromName !== '' ? $this->encode($fromName) . " <{$from}>" : $from,
            'Message-ID' => $messageId,
            'MIME-Version' => '1.0',
        ];
        if ($replyTo) {
            $headers['Reply-To'] = $replyTo;
        }

        if ($html !== '' && $text !== '') {
            $boundary = 'b' . bin2hex(random_bytes(12));
            $headers['Content-Type'] = "multipart/alternative; boundary=\"{$boundary}\"";
            $body = "--{$boundary}\r\n" . $this->part('text/plain', $text)
                  . "--{$boundary}\r\n" . $this->part('text/html', $html)
                  . "--{$boundary}--\r\n";
        } else {
            $type = $html !== '' ? 'text/html' : 'text/plain';
            $headers['Content-Type'] = "{$type}; charset=UTF-8";
            $headers['Content-Transfer-Encoding'] = 'base64';
            $body = chunk_split(base64_encode($html !== '' ? $html : $text));
        }

        $recipient = empty($message['toName']) ? $to : $this->encode($message['toName']) . " <{$to}>";
        $subject = $this->encode((string)($message['subject'] ?? ''));

        if (!mail($recipient, $subject, $body, $headers, '-f' . $from)) {
            throw new EmailException('mail() could not hand the message to the local mail server', 502);
        }
        return $messageId;
    }

    private function part($type, $content) {
        return "Content-Type: {$type}; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
             . chunk_split(base64_encode($content)) . "\r\n";
    }

    // RFC 2047, only when the value is not plain ASCII
    private function encode($value) {
        return preg_match('/[^\x20-\x7e]/', $value) ? '=?UTF-8?B?' . base64_encode($value) . '?=' : $value;
    }
}
