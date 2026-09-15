<?php
// Execute the real API entry point in a fresh process and disposable site.
declare(strict_types=1);

$request = json_decode(stream_get_contents(STDIN), true);
$siteRoot = $argv[1];
require $siteRoot . '/admin/bootstrap.php';
editor_start_session();
$_SESSION = ['editor_csrf' => 'fixture-csrf'];
if ($request['role'] !== null) {
    $_SESSION['editor_user'] = ['username' => $request['role'], 'role' => $request['role']];
}
$_GET = ['action' => $request['action']] + ($request['query'] ?? []);
$_POST = $request['payload'] ?? [];
$_SERVER['REQUEST_METHOD'] = $request['method'];
$_SERVER['SCRIPT_NAME'] = '/admin/api.php';

// php://input is empty in CLI. Supply the request bytes without altering API code.
final class AdminRequestInput
{
    public $context;
    public static string $body;
    private int $position = 0;
    public function stream_open($path, $mode, $options, &$openedPath): bool { return $path === 'php://input'; }
    public function stream_read($count): string
    {
        $result = substr(self::$body, $this->position, $count);
        $this->position += strlen($result);
        return $result;
    }
    public function stream_eof(): bool { return $this->position >= strlen(self::$body); }
    public function stream_stat(): array { return []; }
}
AdminRequestInput::$body = $request['raw'] ?? json_encode($_POST);
stream_wrapper_unregister('php');
stream_wrapper_register('php', AdminRequestInput::class);

if (!empty($request['plugin'])) {
    \LiteMD\Plugin::addApiAction('fixture-action', function (array $payload): void {
        editor_json_response(['ok' => true, 'value' => $payload['value'] ?? null]);
    }, 'POST', ['superadmin']);
}
ob_start();
register_shutdown_function(function (): void {
    $body = ob_get_clean();
    echo json_encode(['status' => http_response_code() ?: 200, 'body' => json_decode($body, true), 'raw' => $body,
        'loggedIn' => isset($_SESSION['editor_user'])]);
});
require $siteRoot . '/admin/api.php';
