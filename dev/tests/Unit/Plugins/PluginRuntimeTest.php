<?php

declare(strict_types=1);
namespace LiteMD\Tests\Unit\Plugins;

use PHPUnit\Framework\TestCase;

// These fixtures contain core and plugin code only: no admin bootstrap or helpers.
final class PluginRuntimeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/litemd-plugin-runtime-' . bin2hex(random_bytes(6));
        foreach (['core', 'plugins'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(PROJECT_ROOT . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') continue;
                $target = $this->root . substr($file->getPathname(), strlen(PROJECT_ROOT));
                if (!is_dir(dirname($target))) mkdir(dirname($target), 0775, true);
                copy($file->getPathname(), $target);
            }
        }
        mkdir($this->root . '/content/staging/_plugins/gallery', 0775, true);
        mkdir($this->root . '/content/public/_plugins/gallery', 0775, true);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        rmdir($this->root);
    }

    // Capture actual handler output and the loaded files even when a response exits.
    private function runPlugin(string $operation): array
    {
        $code = 'require ' . var_export($this->root . '/core/polyfills.php', true) . ';'
            . 'require ' . var_export($this->root . '/core/Plugin.php', true) . ';'
            . 'require ' . var_export($this->root . '/core/BasePath.php', true) . ';'
            . 'require ' . var_export($this->root . '/core/PluginLoader.php', true) . ';'
            . 'ob_start(); register_shutdown_function(function () {'
            . '$body=ob_get_clean(); echo json_encode(["body"=>json_decode($body,true),"raw"=>$body,"adminFiles"=>'
            . 'array_values(array_filter(get_included_files(),fn($p)=>strpos($p,"/admin/")!==false))]); });'
            . $operation;
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors);
        $result = json_decode($out, true);
        $this->assertIsArray($result, $out . $errors);
        $this->assertSame('', $errors);
        $this->assertSame([], $result['adminFiles']);
        $this->assertIsArray($result['body'], $result['raw']);
        return $result['body'];
    }

    public function test_registration_uses_core_only_without_initializing_history_or_logs(): void
    {
        file_put_contents($this->root . '/config.php', '<?php return ["installed_plugins"=>["gallery","glossary","mailerlite","users","mysql"]];');
        $result = $this->runPlugin('\LiteMD\PluginLoader::loadInstalled(); echo json_encode(["errors"=>\LiteMD\PluginLoader::errors()]);');
        $this->assertSame([], $result['errors']);
        $this->assertFileDoesNotExist($this->root . '/.config.lock');
        $this->assertDirectoryDoesNotExist($this->root . '/content/.history');
        $this->assertDirectoryDoesNotExist($this->root . '/admin');
    }

    public function test_config_updates_preserve_other_settings_refresh_cache_and_record_history(): void
    {
        $original = '<?php return ["site_name"=>"Original","plugins"=>["other"=>["keep"=>true],"users"=>["keep"=>42]]];';
        file_put_contents($this->root . '/config.php', $original);
        $result = $this->runPlugin('\LiteMD\ConfigLoader::load();'
            . '\LiteMD\ConfigLoader::updatePlugin("users",function (&$s) {$s["smtp"]=["host"=>"fixture"];},"SMTP fixture");'
            . '\LiteMD\ConfigLoader::updatePlugin("gallery",function (&$s) {$s["enabled"]=true;},"Gallery fixture");'
            . 'echo json_encode(["config"=>\LiteMD\ConfigLoader::load(),"versions"=>\LiteMD\History::journalEntries("config.php"),"log"=>\LiteMD\ActivityLog::tail()]);');
        $this->assertSame('Original', $result['config']['site_name']);
        $this->assertSame(['keep' => true], $result['config']['plugins']['other']);
        $this->assertSame(42, $result['config']['plugins']['users']['keep']);
        $this->assertTrue($result['config']['plugins']['gallery']['enabled']);
        $this->assertCount(2, $result['versions']);
        $this->assertSame(sha1($original), $result['versions'][0]['hash']);
        $this->assertStringContainsString('Gallery fixture', $result['log'][0]);
    }

    public function test_failed_config_callback_leaves_file_unchanged_and_releases_lock(): void
    {
        $original = '<?php return ["site_name"=>"Original"];';
        file_put_contents($this->root . '/config.php', $original);
        $result = $this->runPlugin('try {\LiteMD\ConfigLoader::update(function (&$c) {$c["site_name"]="broken";throw new RuntimeException("stop");},"Not logged");} catch (RuntimeException $e) {}'
            . '$before=\LiteMD\ConfigLoader::readFresh();'
            . '\LiteMD\ConfigLoader::updatePlugin("gallery",function (&$s) {$s["ok"]=true;},"Successful update");'
            . 'echo json_encode(["before"=>$before,"log"=>\LiteMD\ActivityLog::tail()]);');
        $this->assertSame(['site_name' => 'Original'], $result['before']);
        $this->assertCount(1, $result['log']);
        $this->assertStringContainsString('Successful update', $result['log'][0]);
    }

    public function test_real_plugin_writes_and_errors_need_no_admin_helpers(): void
    {
        $gallery = $this->runPlugin('\LiteMD\PluginLoader::loadClass("gallery");'
            . '\LiteMD\Content::setCurrent(\LiteMD\Content::stagingDir());'
            . '\LiteMD\Plugins\Gallery\Plugin::apiSave(["slug"=>"album","images"=>[["src"=>"images/photo.jpg"]]]);');
        $this->assertTrue($gallery['ok']);
        $this->assertFileExists($this->root . '/content/staging/_plugins/gallery/album.json');
        $this->assertFileDoesNotExist($this->root . '/content/public/_plugins/gallery/album.json');
        $glossary = $this->runPlugin('\LiteMD\PluginLoader::loadClass("glossary");'
            . '\LiteMD\Content::setCurrent(\LiteMD\Content::stagingDir());'
            . '\LiteMD\Plugins\Glossary\Plugin::apiSave(["terms"=>["Term"=>"Definition"]]);');
        $this->assertSame(1, $glossary['count']);
        $mysql = $this->runPlugin('\LiteMD\PluginLoader::loadClass("mysql");'
            . '\LiteMD\Plugins\Mysql\Plugin::apiSaveSettings(["name"=>"fixture","host"=>"unused"]);');
        $this->assertTrue($mysql['ok']);
        $users = $this->runPlugin('\\LiteMD\\PluginLoader::loadClass("users");'
            . '\\LiteMD\\Plugins\\Users\\Plugin::apiSmtpSave(["host"=>"unused","from_email"=>"fixture@example.org"]);');
        $this->assertTrue($users['ok']);
        // Exercise MailerLite's local persistence without calling its remote API.
        $settings = $this->runPlugin('\\LiteMD\\PluginLoader::loadClass("mailerlite");'
            . '(new ReflectionMethod(\\LiteMD\\Plugins\\Mailerlite\\Plugin::class,"saveSettings"))->invoke(null,"fixture-key","fixture@example.org","fixture-secret");'
            . 'echo json_encode(\\LiteMD\\ConfigLoader::getPluginConfig("mailerlite"));');
        $this->assertSame('fixture-secret', $settings['webhook_secret']);
        $invalid = $this->runPlugin('\LiteMD\PluginLoader::loadClass("gallery");'
            . '\LiteMD\Plugins\Gallery\Plugin::apiSave(["slug"=>"../escape"]);');
        $this->assertFalse($invalid['ok']);
    }

    public function test_gallery_reference_updates_keep_history_without_loading_publish_code(): void
    {
        $original = '{"images":[{"src":"images/photo.jpg"}]}';
        file_put_contents($this->root . '/content/staging/_plugins/gallery/album.json', $original);
        $result = $this->runPlugin('\LiteMD\PluginLoader::loadClass("gallery");'
            . '$updated=\LiteMD\Plugins\Gallery\Plugin::updateMediaReferences([],['
            . '"contentDir"=>\LiteMD\Content::stagingDir(),"subdir"=>"images","from"=>"photo.jpg","to"=>"renamed.jpg","prefix"=>false]);'
            . 'echo json_encode(["updated"=>$updated,"history"=>\LiteMD\History::journalEntries()]);');
        $this->assertSame(['_plugins/gallery/album.json'], $result['updated']);
        $this->assertSame(sha1($original), $result['history'][0]['hash']);
        $this->assertStringContainsString('images/renamed.jpg', file_get_contents($this->root . '/content/staging/_plugins/gallery/album.json'));
    }

    public function test_history_pruning_keeps_published_blobs_without_admin_code(): void
    {
        file_put_contents($this->root . '/config.php', '<?php return ["max_backups"=>1];');
        $result = $this->runPlugin('$file=\LiteMD\Content::stagingDir()."/page.md";'
            . 'file_put_contents($file,"published"); $published=\LiteMD\History::record($file,"page.md");'
            . 'mkdir(\LiteMD\History::manifestsDir()); file_put_contents(\LiteMD\History::manifestsDir()."/fixture.json",json_encode(["files"=>["page.md"=>$published]]));'
            . 'file_put_contents($file,"old draft"); $old=\LiteMD\History::record($file,"page.md");'
            . 'file_put_contents($file,"latest draft"); \LiteMD\History::record($file,"page.md");'
            . 'echo json_encode(["published"=>\LiteMD\History::getBlob($published),"old"=>\LiteMD\History::getBlob($old),"entries"=>\LiteMD\History::journalEntries()]);');
        $this->assertSame('published', $result['published']);
        $this->assertNull($result['old']);
        $this->assertCount(1, $result['entries']);
    }

    public function test_concurrent_config_writers_keep_each_plugins_changes(): void
    {
        // Hold each callback briefly so writers contend for the same config lock.
        $writers = [];
        for ($i = 0; $i < 3; $i++) {
            $code = 'require ' . var_export($this->root . '/core/ConfigLoader.php', true) . ';'
                . '\\LiteMD\\ConfigLoader::updatePlugin("worker-' . $i . '",function (&$s) {usleep(50000);$s["saved"]=true;},"Saved worker");';
            $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $writers[] = [$process, $pipes];
        }
        foreach ($writers as [$process, $pipes]) {
            $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
            $errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), $errors);
            $this->assertSame('', $out . $errors);
        }
        $config = $this->runPlugin('echo json_encode(\\LiteMD\\ConfigLoader::load());');
        foreach (range(0, 2) as $i) {
            $this->assertTrue($config['plugins']['worker-' . $i]['saved']);
        }
    }

}
