<?php
namespace Dosya\Backup\Tests\unit\Wp\Admin;

use Dosya\Backup\Jobs\RestoreJob;
use Dosya\Backup\Jobs\Warnings;
use Dosya\Backup\Wp\Admin\AdminPage;
use Dosya\Backup\Wp\Admin\Notices;
use PHPUnit\Framework\TestCase;

final class SmallRulesTest extends TestCase
{
    public function testADismissedNoticeDoesNotHideTheNextOne(): void
    {
        $failed = ['key' => 'failed', 'value' => 'job1', 'type' => 'error', 'message' => 'a'];
        $lost = ['key' => 'connection', 'value' => '500', 'type' => 'warning', 'message' => 'b'];
        $seen = [];
        $dismissed = function (string $key) use (&$seen): string { return $seen[$key] ?? ''; };
        $this->assertSame($failed, Notices::pick([$failed, $lost], $dismissed));
        $seen['failed'] = 'job1';
        $this->assertSame($lost, Notices::pick([$failed, $lost], $dismissed));
        $seen['connection'] = '500';
        $this->assertNull(Notices::pick([$failed, $lost], $dismissed));
        $seen['failed'] = 'job0';
        $this->assertSame($failed, Notices::pick([$failed, $lost], $dismissed));
    }

    public function testAnUploadedPieceFitsWhatTheHostAllows(): void
    {
        foreach ([8192, 65536, 102400, 131072, 2097152, 67108864] as $limit) {
            $size = AdminPage::chunkSize($limit);
            $this->assertLessThan($limit, $size);
            $this->assertGreaterThan($limit >= 2097152 ? 1048575 : $limit / 2, $size);
        }
        $this->assertSame(262144, AdminPage::chunkSize(0));
    }

    public function testWarningsPastTheLimitAreCounted(): void
    {
        $c = ['warnings' => []];
        for ($i = 0; $i < Warnings::MAX; $i++) {
            Warnings::add($c, 'w' . $i);
        }
        $this->assertCount(Warnings::MAX, Warnings::all($c));
        Warnings::add($c, 'x');
        Warnings::add($c, 'y');
        $all = Warnings::all($c);
        $this->assertCount(Warnings::MAX + 1, $all);
        $this->assertSame('And 2 more like these, which are not listed.', end($all));
    }

    public function testAPageThatOnlyLooksFine(): void
    {
        $this->assertTrue(RestoreJob::looksHealthy(200, '<html><body>How we fixed a fatal error in our shop</body></html>'));
        foreach (['', "\n", '<b>Fatal error</b>: Uncaught Error', "PHP Parse error: syntax error", 'There has been a critical error on this website', 'Error establishing a database connection'] as $body) {
            $this->assertFalse(RestoreJob::looksHealthy(200, $body), $body);
        }
        $this->assertFalse(RestoreJob::looksHealthy(503, 'Briefly unavailable'));
        $this->assertFalse(RestoreJob::looksHealthy(0, 'cURL error'));
    }

    public function testVolumesPastNineThousandNineHundredNinetyNineHaveOneName(): void
    {
        $name = sprintf('v%04d.dosya', 10000);
        foreach (['src/Wp/Admin/Download.php' => 'v(\d{4,9})\.dosya', 'src/Wp/Admin/ChunkUpload.php' => 'v\d{4,9}\.dosya'] as $file => $re) {
            $this->assertStringContainsString($re, (string) file_get_contents(SourceStrings::root() . '/' . $file));
            $this->assertSame(1, preg_match('/^' . $re . '$/', $name));
        }
    }
}
