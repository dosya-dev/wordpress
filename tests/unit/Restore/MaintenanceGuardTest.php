<?php
namespace Dosya\Backup\Tests\unit\Restore;

use Dosya\Backup\Restore\MaintenanceGuard;
use Dosya\Backup\Support\Fs;
use PHPUnit\Framework\TestCase;

final class MaintenanceGuardTest extends TestCase
{
    public function testInstallCopiesTheShippedGuardAndRemoveClearsIt(): void
    {
        $content = sys_get_temp_dir() . '/mg-' . bin2hex(random_bytes(4));
        mkdir($content);
        $g = new MaintenanceGuard($content . '/mu-plugins', $content, null, 'dosya-backup-restore-migration/dosya-backup.php');
        $until = time() + 600;
        $g->install($until);
        $this->assertFileExists($g->muPluginPath());
        $this->assertFileEquals(MaintenanceGuard::shippedSource(), $g->muPluginPath(), 'the guard is copied, never generated');
        $this->assertSame([(string) $until, 'dosya-backup-restore-migration/dosya-backup.php'], file($g->lockPath(), FILE_IGNORE_NEW_LINES));
        exec('php -l ' . escapeshellarg($g->muPluginPath()), $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $g->remove();
        $this->assertFileDoesNotExist($g->muPluginPath());
        $this->assertFileDoesNotExist($g->lockPath());
        Fs::rrmdir($content);
    }

    public function testShippedGuardIsAMustUsePluginThatNeverRunsPhpFromAString(): void
    {
        $src = (string) file_get_contents(MaintenanceGuard::shippedSource());
        $this->assertStringContainsString('Plugin Name: dosya restore guard', $src);
        $this->assertStringContainsString("defined('ABSPATH')", $src);
        $this->assertStringContainsString('unlink(__FILE__)', $src, 'the guard removes itself once its deadline passes');
        $this->assertStringNotContainsString('eval(', $src);
    }

    /**
     * The guard switches the plugins off that ask for a second factor, so it has to close every door itself.
     *
     * @dataProvider requests
     */
    public function testWhoGetsInWhileARestoreRuns(bool $in, array $request): void
    {
        $content = sys_get_temp_dir() . '/mg-' . bin2hex(random_bytes(4));
        mkdir($content);
        $g = new MaintenanceGuard($content . '/mu-plugins', $content);
        $g->install(time() + 600);
        $wordpress = <<<'PHP'
<?php
ob_start();
$r = json_decode($argv[3], true);
define('ABSPATH', '/');
define('WP_CONTENT_DIR', $argv[1]);
if (!empty($r['xmlrpc'])) { define('XMLRPC_REQUEST', true); }
if (!empty($r['cli'])) { define('WP_CLI', true); }
$_REQUEST = isset($r['action']) ? ['action' => $r['action']] : [];
$hooks = [];
function add_filter() {}
function add_action($hook, $do, $priority = 10) { $GLOBALS['hooks'][$hook] = [$do, $priority]; }
function sanitize_text_field($s) { return $s; }
function wp_unslash($s) { return $s; }
function wp_doing_cron() { return !empty($GLOBALS['r']['cron']); }
function wp_doing_ajax() { return !empty($GLOBALS['r']['ajax']); }
function current_user_can($c) { return $c === 'manage_options' && !empty($GLOBALS['r']['admin']); }
function status_header($code) { echo $code, ' '; }
function nocache_headers() {}
require $argv[2];
if ($hooks['wp_loaded'][1] <= 20) { echo 'before the scheduler starts '; }
$hooks['wp_loaded'][0]();
echo 'in';
PHP;
        file_put_contents($content . '/wordpress.php', $wordpress);
        $args = array_map('escapeshellarg', [PHP_BINARY, $content . '/wordpress.php', $content, $g->muPluginPath(), (string) json_encode($request)]);
        $out = (string) shell_exec(implode(' ', $args) . ' 2>&1');
        Fs::rrmdir($content);
        if ($in) {
            $this->assertSame('in', $out);
        } else {
            $this->assertStringStartsWith('503 This site is being restored', $out);
        }
    }

    public static function requests(): array
    {
        return [
            'a stranger on any page, the sign-in form, REST or XML-RPC' => [false, []],
            'a stranger who names our action outside admin-ajax' => [false, ['action' => 'dosya_step']],
            'a stranger calling another Ajax action' => [false, ['ajax' => true, 'action' => 'heartbeat']],
            'a password sent to XML-RPC, even a right one' => [false, ['admin' => true, 'xmlrpc' => true]],
            'an administrator who is signed in' => [true, ['admin' => true]],
            'WP-CLI' => [true, ['cli' => true]],
            'the scheduler' => [true, ['cron' => true]],
            'our own Ajax actions, which check the visitor themselves' => [true, ['ajax' => true, 'action' => 'dosya_step']],
            'the queue calling itself' => [true, ['ajax' => true, 'action' => 'as_async_request_queue_runner']],
        ];
    }

    public function testInstallFailsLoudlyWhenTheShippedGuardIsMissing(): void
    {
        $content = sys_get_temp_dir() . '/mg-' . bin2hex(random_bytes(4));
        mkdir($content);
        $g = new MaintenanceGuard($content . '/mu-plugins', $content, $content . '/missing.php');
        $this->expectException(\RuntimeException::class);
        try {
            $g->install(time() + 600);
        } finally {
            Fs::rrmdir($content);
        }
    }
}
