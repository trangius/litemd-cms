<?php
declare(strict_types=1);
namespace LiteMD\Tests\Unit\Plugins;

use LiteMD\Plugin;
use LiteMD\Plugins\Users\Auth;
use LiteMD\Plugins\Users\Plugin as Users;
use PHPUnit\Framework\TestCase;

final class UsersSessionTest extends TestCase
{
    private array $session;
    private array $services;

    protected function setUp(): void
    {
        require_once PROJECT_ROOT . '/plugins/users/Auth.php';
        require_once PROJECT_ROOT . '/plugins/users/Plugin.php';
        $this->session = $_SESSION ?? [];
        $this->services = (new \ReflectionProperty(Plugin::class, 'services'))->getValue();
        Auth::logout();
    }

    protected function tearDown(): void
    {
        Auth::logout();
        $_SESSION = $this->session;
        (new \ReflectionProperty(Plugin::class, 'services'))->setValue(null, $this->services);
    }

    public function test_deleted_member_cannot_read_private_content(): void
    {
        $_SESSION['user_id'] = 12;
        Plugin::addService('database', fn() => new class {
            public function prepare($sql) { return new class {
                public function execute($args) {}
                public function fetch() { return false; }
            }; }
        });
        $this->assertFalse(Auth::isLoggedIn());
        $this->assertArrayNotHasKey('user_id', $_SESSION);
        $rendered = Users::filterMembersOnly(['html' => 'PRIVATE'], [
            'meta' => ['member' => 'yes'], 'isLoggedIn' => Auth::isLoggedIn(),
        ]);
        $this->assertStringNotContainsString('PRIVATE', $rendered['html']);
    }

    public function test_member_logout_preserves_admin_and_csrf(): void
    {
        $_SESSION = ['user_id' => 12, 'editor_user' => ['username' => 'admin'], 'editor_csrf' => 'token'];
        Auth::logout();
        $this->assertSame(['editor_user' => ['username' => 'admin'], 'editor_csrf' => 'token'], $_SESSION);
    }

    public function test_session_configuration_is_secure_and_idempotent(): void
    {
        $dir = sys_get_temp_dir() . '/litemd-session-' . bin2hex(random_bytes(6));
        mkdir($dir . '/core', 0775, true);
        copy(PROJECT_ROOT . '/core/Session.php', $dir . '/core/Session.php');
        copy(PROJECT_ROOT . '/core/Http.php', $dir . '/core/Http.php');
        $code = 'require ' . var_export($dir . '/core/Session.php', true) . ';'
            . '$_SERVER["HTTPS"]="on"; \LiteMD\Session::start(); $id=session_id();'
            . '\LiteMD\Session::start(); echo json_encode([session_get_cookie_params(),$id===session_id(),session_save_path()]); session_destroy();';
        try {
            exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code), $out, $status);
            $this->assertSame(0, $status);
            [$params, $sameId, $path] = json_decode(implode('', $out), true);
            $this->assertTrue($params['httponly']);
            $this->assertTrue($params['secure']);
            $this->assertSame('Lax', $params['samesite']);
            $this->assertSame(604800, $params['lifetime']);
            $this->assertTrue($sameId);
            $this->assertSame(realpath($dir . '/content/.sessions'), $path);
        } finally {
            unlink($dir . '/core/Session.php');
            unlink($dir . '/core/Http.php');
            rmdir($dir . '/core');
            rmdir($dir . '/content/.sessions');
            rmdir($dir . '/content');
            rmdir($dir);
        }
    }
}
