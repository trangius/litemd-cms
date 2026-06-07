<?php

declare(strict_types=1);

namespace LiteMD\Tests\Unit\Plugins;

use LiteMD\Plugins\Users\Plugin as UsersPlugin;
use PHPUnit\Framework\TestCase;

// ----------------------------------------------------------------------------
// Tests for the users plugin's menu_items filter — the member-only tagging
// that used to live in MenuLoader::markMemberOnly(). The filter sets the
// generic 'locked' flag (read by MenuRenderer) on items whose linked .md file
// declares "member: yes" in front matter, but only for anonymous visitors.
// ----------------------------------------------------------------------------
final class UsersPluginMenuLockTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        // The plugin lives outside the LiteMD\ core namespace the test
        // autoloader covers, so it is required directly
        require_once PROJECT_ROOT . '/plugins/users/Plugin.php';

        $this->tmpDir = sys_get_temp_dir() . '/litemd_test_' . uniqid();
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        // Remove the fixture files and the temp dir itself
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    // ----------------------------------------------------------------------------
    // Run the filter as an anonymous visitor against this test's content dir.
    // ----------------------------------------------------------------------------
    private function filterAnonymous(array $items): array
    {
        return UsersPlugin::filterMenuItems($items, [
            'isLoggedIn' => false,
            'contentDir' => $this->tmpDir,
        ]);
    }

    public function test_flags_member_pages_as_locked(): void
    {
        file_put_contents($this->tmpDir . '/members.md', "---\ntitle: Members Only\nmember: yes\n---\nContent");

        $items = $this->filterAnonymous([
            ['title' => 'Members', 'slug' => 'members', 'mdPath' => 'members.md', 'children' => []],
        ]);

        $this->assertTrue($items[0]['locked']);
    }

    public function test_does_not_flag_non_member_pages(): void
    {
        file_put_contents($this->tmpDir . '/public.md', "---\ntitle: Public\n---\nContent");

        $items = $this->filterAnonymous([
            ['title' => 'Public', 'slug' => 'public', 'mdPath' => 'public.md', 'children' => []],
        ]);

        $this->assertArrayNotHasKey('locked', $items[0]);
    }

    public function test_handles_missing_md_files(): void
    {
        $items = $this->filterAnonymous([
            ['title' => 'Ghost', 'slug' => 'ghost', 'mdPath' => 'ghost.md', 'children' => []],
        ]);

        $this->assertArrayNotHasKey('locked', $items[0]);
    }

    public function test_handles_null_mdPath(): void
    {
        $items = $this->filterAnonymous([
            ['title' => 'External', 'slug' => null, 'mdPath' => null, 'children' => []],
        ]);

        $this->assertArrayNotHasKey('locked', $items[0]);
    }

    public function test_flags_nested_children(): void
    {
        file_put_contents($this->tmpDir . '/secret.md', "---\nmember: yes\n---\nContent");

        $items = $this->filterAnonymous([
            ['title' => 'Parent', 'slug' => 'parent', 'mdPath' => null, 'children' => [
                ['title' => 'Secret', 'slug' => 'secret', 'mdPath' => 'secret.md', 'children' => []],
            ]],
        ]);

        $this->assertTrue($items[0]['children'][0]['locked']);
    }

    public function test_logged_in_visitors_get_no_locks(): void
    {
        file_put_contents($this->tmpDir . '/members.md', "---\nmember: yes\n---\nContent");

        $items = UsersPlugin::filterMenuItems(
            [['title' => 'Members', 'slug' => 'members', 'mdPath' => 'members.md', 'children' => []]],
            ['isLoggedIn' => true, 'contentDir' => $this->tmpDir]
        );

        $this->assertArrayNotHasKey('locked', $items[0]);
    }
}
