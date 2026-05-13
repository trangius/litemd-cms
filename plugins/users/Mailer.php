<?php

declare(strict_types=1);

namespace LiteMD\Plugins\Users;

use LiteMD\ConfigLoader;

// Simple SMTP mailer.
// Sends HTML email through SMTP or the MailerSend API.
final class Mailer
{
    // Send one HTML email.
    public static function send(string $to, string $subject, string $htmlBody): bool
    {
        $cfg = self::getSmtpConfig();

        if ($cfg['from_email'] === '') {
            throw new \RuntimeException('From email is not configured. Go to Advanced > Users to set it up.');
        }

        // Use the MailerSend API when it is enabled.
        if ($cfg['use_api']) {
            if ($cfg['api_key'] === '') {
                throw new \RuntimeException('MailerSend API key is required when Web API is enabled.');
            }
            return self::sendViaApi($to, $subject, $htmlBody, $cfg);
        }

        if ($cfg['host'] === '') {
            throw new \RuntimeException('SMTP is not configured. Go to Advanced > Users to set it up.');
        }

        $encryption = strtolower($cfg['encryption']);
        $host = $cfg['host'];
        $port = (int) $cfg['port'];

        // SSL connects directly with the ssl:// prefix.
        $address = ($encryption === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;

        $socket = @stream_socket_client($address, $errno, $errstr, 10);
        if (!$socket) {
            throw new \RuntimeException('Could not connect to SMTP server: ' . $errstr);
        }

        // Set the read and write timeout.
        stream_set_timeout($socket, 10);

        try {
            // Read the server greeting.
            self::expectCode($socket, 220);

            // Start the SMTP session.
            self::command($socket, 'EHLO localhost', 250);

            // Upgrade to TLS when needed.
            if ($encryption === 'tls') {
                self::command($socket, 'STARTTLS', 220);
                $crypto = stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT);
                if (!$crypto) {
                    throw new \RuntimeException('STARTTLS failed.');
                }
                // Start a new SMTP session after TLS.
                self::command($socket, 'EHLO localhost', 250);
            }

            // Authenticate when credentials are configured.
            if ($cfg['username'] !== '') {
                self::command($socket, 'AUTH LOGIN', 334);
                self::command($socket, base64_encode($cfg['username']), 334);
                self::command($socket, base64_encode($cfg['password']), 235);
            }

            // Send the mail envelope.
            self::command($socket, 'MAIL FROM:<' . $cfg['from_email'] . '>', 250);
            self::command($socket, 'RCPT TO:<' . $to . '>', 250);

            // Start the message body.
            self::command($socket, 'DATA', 354);

            // Build the message headers and body.
            $fromHeader = $cfg['from_name'] !== ''
                ? '=?UTF-8?B?' . base64_encode($cfg['from_name']) . '?= <' . $cfg['from_email'] . '>'
                : $cfg['from_email'];
            $subjectEncoded = '=?UTF-8?B?' . base64_encode($subject) . '?=';

            $message = "From: {$fromHeader}\r\n"
                . "To: {$to}\r\n"
                . "Subject: {$subjectEncoded}\r\n"
                . "Date: " . date('r') . "\r\n"
                . "MIME-Version: 1.0\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\n"
                . "\r\n"
                . $htmlBody . "\r\n"
                . ".";
            self::command($socket, $message, 250);

            // Close the SMTP session.
            self::command($socket, 'QUIT', 221);

        } finally {
            fclose($socket);
        }

        return true;
    }

    // Read the SMTP settings with defaults.
    private static function getSmtpConfig(): array
    {
        $usersConfig = ConfigLoader::getPluginConfig('users', []);
        $smtp = $usersConfig['smtp'] ?? [];

        return [
            'host'       => (string) ($smtp['host'] ?? ''),
            'port'       => (int) ($smtp['port'] ?? 587),
            'encryption' => (string) ($smtp['encryption'] ?? 'tls'),
            'username'   => (string) ($smtp['username'] ?? ''),
            'password'   => (string) ($smtp['password'] ?? ''),
            'from_email' => (string) ($smtp['from_email'] ?? ''),
            'from_name'  => (string) ($smtp['from_name'] ?? ''),
            'use_api'    => (bool) ($smtp['use_api'] ?? false),
            'api_key'    => (string) ($smtp['api_key'] ?? ''),
        ];
    }

    // Send email through the MailerSend HTTP API.
    private static function sendViaApi(string $to, string $subject, string $htmlBody, array $cfg): bool
    {
        $payload = json_encode([
            'from' => [
                'email' => $cfg['from_email'],
                'name'  => $cfg['from_name'],
            ],
            'to' => [
                ['email' => $to],
            ],
            'subject' => $subject,
            'html'    => $htmlBody,
        ]);

        $ch = curl_init('https://api.mailersend.com/v1/email');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $cfg['api_key'],
            ],
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            throw new \RuntimeException('MailerSend API request failed: ' . $error);
        }

        // MailerSend returns 202 on success.
        if ($httpCode !== 202) {
            $body = json_decode($response, true);
            $msg  = $body['message'] ?? $response;
            throw new \RuntimeException('MailerSend API error (' . $httpCode . '): ' . $msg);
        }

        return true;
    }

    // Send one SMTP command and check the reply code.
    private static function command($socket, string $cmd, int $expectedCode): string
    {
        fwrite($socket, $cmd . "\r\n");
        return self::expectCode($socket, $expectedCode);
    }

    // Read one SMTP reply, including multi-line replies.
    private static function expectCode($socket, int $expected): string
    {
        $fullResponse = '';

        // Keep reading until the server ends the reply.
        do {
            $line = fgets($socket, 512);
            if ($line === false) {
                throw new \RuntimeException('SMTP connection lost.');
            }
            $fullResponse .= $line;
            $code = (int) substr($line, 0, 3);
            $continued = (isset($line[3]) && $line[3] === '-');
        } while ($continued);

        if ($code !== $expected) {
            throw new \RuntimeException('SMTP error: expected ' . $expected . ', got: ' . trim($fullResponse));
        }

        return $fullResponse;
    }
}
