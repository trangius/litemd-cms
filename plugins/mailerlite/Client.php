<?php

declare(strict_types=1);
namespace LiteMD\Plugins\Mailerlite;

use LiteMD\OperationException;

// Preserve HTTP failures separately from a confirmed missing subscriber.
final class Client
{
    private string $apiKey;
    /** @var callable */
    private $transport;

    public function __construct(string $apiKey, ?callable $transport = null)
    {
        $this->apiKey = $apiKey;
        $this->transport = $transport ?? [self::class, 'send'];
    }

    // Settings validation uses a read-only request before credentials are saved.
    public function checkConnection(): void
    {
        $response = $this->request('GET', 'subscribers?limit=1');
        if (!isset($response['data']) || !is_array($response['data'])) {
            throw new OperationException('MailerLite returned an invalid response.', 502);
        }
    }

    // Only an explicit 404 from the subscriber lookup means absent.
    public function subscriber(string $email): ?array
    {
        $response = $this->request('GET', 'subscribers/' . rawurlencode($email), [], true);
        return $response === null ? null : $this->validatedSubscriber($response, $email);
    }

    // MailerLite's returned status decides the result, even if it refused reactivation.
    public function setSubscription(string $email, bool $subscribe): int
    {
        if ($subscribe) {
            $response = $this->request('POST', 'subscribers', ['email' => $email, 'status' => 'active']);
        } else {
            $subscriber = $this->subscriber($email);
            if ($subscriber === null) return 0;
            $response = $this->request('PUT', 'subscribers/' . rawurlencode((string) $subscriber['id']), ['status' => 'unsubscribed']);
        }
        $subscriber = $this->validatedSubscriber($response, $email);
        return self::subscriptionFlag($subscriber['status']);
    }

    // Shared by reads, writes, and webhook event validation.
    public static function subscriptionFlag(string $status): ?int
    {
        if ($status === 'active') return 1;
        return in_array($status, ['unsubscribed', 'bounced', 'junk', 'unconfirmed'], true) ? 0 : null;
    }

    // Reject incomplete or unexpected responses before they can change local data.
    private function validatedSubscriber(array $response, string $email): array
    {
        $data = $response['data'] ?? null;
        if (!is_array($data) || !isset($data['id'], $data['email'], $data['status'])
            || !is_scalar($data['id']) || !is_string($data['email']) || !is_string($data['status'])
            || strcasecmp($email, $data['email']) !== 0 || self::subscriptionFlag($data['status']) === null) {
            throw new OperationException('MailerLite returned an invalid subscriber. Local status was not changed.', 502);
        }
        return $data;
    }

    // Transport returns raw bytes and a status; JSON error bodies never count as success.
    private function request(string $method, string $endpoint, array $body = [], bool $allowMissing = false): ?array
    {
        if ($this->apiKey === '') {
            throw new OperationException('Save a MailerLite API key before syncing.', 400);
        }
        $response = ($this->transport)($method, $endpoint, $body, $this->apiKey);
        $status = (int) ($response['status'] ?? 0);
        if ($allowMissing && $status === 404) return null;
        if ($status !== 200 && !($method === 'POST' && $status === 201)) {
            $message = $status === 429 ? 'MailerLite rate limit reached. Wait a minute, then retry.'
                : (in_array($status, [401, 403], true) ? 'MailerLite rejected the API key. Check the saved settings.'
                : 'MailerLite could not confirm the change. Local status was not changed.');
            throw new OperationException($message, 502);
        }
        $decoded = json_decode((string) ($response['body'] ?? ''), true);
        if (!is_array($decoded)) {
            throw new OperationException('MailerLite returned an invalid response. Local status was not changed.', 502);
        }
        return $decoded;
    }

    // Production transport stays inside this plugin; tests supply a deterministic transport.
    private static function send(string $method, string $endpoint, array $body, string $apiKey): array
    {
        $ch = curl_init('https://connect.mailerlite.com/api/' . $endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CUSTOMREQUEST => $method,
        ]);
        if ($body !== []) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        $result = curl_exec($ch);
        $status = $result === false ? 0 : (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => $result === false ? '' : $result];
    }
}
