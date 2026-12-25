<?php
namespace Dosya\Backup\Tests\unit\Restore;

use Dosya\Backup\Restore\Staging;
use Dosya\Backup\Support\Fs;
use Dosya\Backup\Support\WebDeny;
use PHPUnit\Framework\TestCase;

final class StagingTest extends TestCase
{
    private const NOW = 1760000000;
    private const DAY = 86400;

    private string $tmp;
    private string $root;
    private Staging $staging;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/staging-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/wp-content', 0777, true);
        $this->root = $this->tmp . '/wp-content/dosya-restore-staging';
        $this->staging = new Staging($this->tmp . '/wp-content/');
    }

    protected function tearDown(): void
    {
        Fs::rrmdir($this->tmp);
    }

    /** A folder as a restore leaves it, last changed $age seconds before NOW. */
    private function leftover(string $name, int $age, string $file = '0/1.part'): string
    {
        Fs::ensureDir(dirname($this->root . '/' . $name . '/' . $file));
        file_put_contents($this->root . '/' . $name . '/' . $file, 'x');
        touch($this->root . '/' . $name, self::NOW - $age);
        clearstatcache();
        return $this->root . '/' . $name;
    }

    public function testEveryRestoreGetsAFolderNobodyCanGuess(): void
    {
        $names = [];
        for ($i = 0; $i < 50; $i++) {
            $names[] = $name = Staging::newName();
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $name);
        }
        $this->assertCount(50, array_unique($names));
        $this->assertSame($this->root . '/' . $names[0], $this->staging->dir($names[0]));
    }

    public function testTheRootTellsWebServersToServeNothing(): void
    {
        $this->staging->open();
        foreach (WebDeny::FILES as $name => $body) {
            $this->assertStringEqualsFile($this->root . '/' . $name, $body);
        }
        // what a host put there itself stays
        file_put_contents($this->root . '/.htaccess', 'Require host example.org');
        $this->staging->open();
        $this->assertStringEqualsFile($this->root . '/.htaccess', 'Require host example.org');
    }

    /** @dataProvider badNames */
    public function testOnlyItsOwnKindOfNameLeadsToAFolder(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->staging->remove($name);
    }

    public function badNames(): array
    {
        return [[''], ['.'], ['..'], ['../../uploads'], [str_repeat('a', 31)], [str_repeat('a', 33)], [str_repeat('A', 32)],
            [str_repeat('a', 32) . "\n"], [str_repeat('a', 32) . '/..'], ['.htaccess']];
    }

    public function testRemovingAFolderLeavesTheOthers(): void
    {
        $mine = Staging::newName();
        $gone = $this->leftover($mine, 0);
        $other = $this->leftover(Staging::newName(), 0);
        $this->staging->remove($mine);
        $this->assertDirectoryDoesNotExist($gone);
        $this->assertDirectoryExists($other);
        $this->staging->remove($mine); // a second time
        $this->assertDirectoryExists($other);
    }

    public function testTheSweepRemovesWhatNobodyEnded(): void
    {
        $this->staging->open();
        $old = [
            // named after the backup, with the real names in it, as earlier versions left it
            $this->leftover(str_repeat('a', 32), self::DAY + 1, 'f/wp-content/plugins/x/x.php'),
            $this->leftover(Staging::newName(), 30 * self::DAY),
        ];
        $fresh = $this->leftover(Staging::newName(), self::DAY - 1);
        $notOurs = $this->leftover('notes', 30 * self::DAY);
        $file = $this->root . '/' . str_repeat('b', 32);
        file_put_contents($file, 'a file, not a folder');
        touch($file, self::NOW - 30 * self::DAY);

        $this->staging->sweep(self::NOW);

        foreach ($old as $dir) {
            $this->assertDirectoryDoesNotExist($dir);
        }
        $this->assertDirectoryExists($fresh, 'a restore of another site may still work in it');
        $this->assertDirectoryExists($notOurs);
        $this->assertFileExists($file);
        foreach (array_keys(WebDeny::FILES) as $name) {
            $this->assertFileExists($this->root . '/' . $name);
        }
    }

    public function testTheSweepNeverFollowsALink(): void
    {
        $precious = $this->tmp . '/precious';
        mkdir($precious);
        file_put_contents($precious . '/keep.txt', 'keep');
        // a link inside a leftover folder, as a restore could have staged it
        $old = $this->leftover(Staging::newName(), 2 * self::DAY);
        symlink($precious, $old . '/link');
        touch($old, self::NOW - 2 * self::DAY);
        // and one in the place of a leftover folder
        $link = $this->root . '/' . Staging::newName();
        symlink($precious, $link);
        touch($precious, self::NOW - 2 * self::DAY);
        clearstatcache();

        $this->staging->sweep(self::NOW);

        $this->assertDirectoryDoesNotExist($old);
        $this->assertTrue(is_link($link));
        $this->assertStringEqualsFile($precious . '/keep.txt', 'keep');
    }

    public function testTheSweepStaysOutOfARootThatIsALink(): void
    {
        $elsewhere = $this->tmp . '/elsewhere';
        mkdir($elsewhere);
        symlink($elsewhere, $this->root);
        $old = $this->leftover(Staging::newName(), 2 * self::DAY);
        $this->staging->sweep(self::NOW);
        $this->assertDirectoryExists($old);
    }

    public function testTheSweepMakesNoFolderOnASiteThatNeverRestored(): void
    {
        $this->staging->sweep(self::NOW);
        $this->assertFileDoesNotExist($this->root);
    }
}
