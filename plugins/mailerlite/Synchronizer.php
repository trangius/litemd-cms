<?php

declare(strict_types=1);
namespace LiteMD\Plugins\Mailerlite;

use LiteMD\OperationException;

require_once __DIR__ . '/Client.php';

// Users owns the member records; this plugin owns their newsletter column.
final class Synchronizer
{
    private $database;
    private Client $client;

    public function __construct($database, Client $client)
    {
        if (!$database) throw new OperationException('Database service not available.', 500);
        $this->database = $database;
        $this->client = $client;
    }

    // A remote failure throws before any UPDATE. A successful response always wins.
    public function setSubscription(int $userId, bool $subscribe): int
    {
        $user = $this->user($userId);
        $flag = $this->client->setSubscription($user['email'], $subscribe);
        $this->apply($user, $flag);
        return $flag;
    }

    // Login sync reads the authoritative state; missing subscribers are inactive.
    public function syncUser(int $userId): int
    {
        return $this->reconcile($this->user($userId));
    }

    // Webhooks trigger a fresh read so delayed events cannot restore an older status.
    public function syncEmail(string $email): void
    {
        $stmt = $this->database->prepare('SELECT id, email, newsletter FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        if ($user) $this->reconcile($user);
    }

    // One member per request keeps sync resumable and avoids long server requests.
    public function syncNext(int $afterId, ?int $maxId = null): array
    {
        $maxId = $maxId ?? (int) $this->database->query('SELECT COALESCE(MAX(id), 0) FROM users')->fetchColumn();
        $stmt = $this->database->prepare('SELECT id, email, newsletter FROM users WHERE id > ? AND id <= ? ORDER BY id LIMIT 1');
        $stmt->execute([$afterId, $maxId]);
        $user = $stmt->fetch();
        if (!$user) return ['checked' => 0, 'updated' => 0, 'after_id' => $afterId, 'max_id' => $maxId, 'done' => true];
        $updated = $this->reconcile($user);
        $id = (int) $user['id'];
        return ['checked' => 1, 'updated' => $updated, 'after_id' => $id, 'max_id' => $maxId, 'done' => $id >= $maxId];
    }

    // Reuse the same validation and write path for login, webhooks, and manual sync.
    private function reconcile(array $user): int
    {
        $subscriber = $this->client->subscriber($user['email']);
        $flag = $subscriber === null ? 0 : Client::subscriptionFlag($subscriber['status']);
        return $this->apply($user, $flag);
    }

    private function user(int $id): array
    {
        $stmt = $this->database->prepare('SELECT id, email, newsletter FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $user = $stmt->fetch();
        if (!$user) throw new OperationException('Member not found.', 404);
        return $user;
    }

    // Match email too, so a response for an old address cannot update a renamed member.
    private function apply(array $user, int $flag): int
    {
        $stmt = $this->database->prepare('UPDATE users SET newsletter = ? WHERE id = ? AND email = ? AND (newsletter <> ? OR newsletter IS NULL)');
        if (!$stmt->execute([$flag, $user['id'], $user['email'], $flag])) {
            throw new OperationException('Could not save the local status. Run sync again to reconcile it.', 500);
        }
        return $stmt->rowCount();
    }
}
