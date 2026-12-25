<?php
namespace Dosya\Backup\Tests\unit\Scan;

use Dosya\Backup\Scan\Excludes;
use PHPUnit\Framework\TestCase;

final class ExcludesTest extends TestCase
{
    public function testGlobSemantics(): void
    {
        $ex = new Excludes(['wp-content/cache/**', '**/.git/**', 'wp-content/wpvivid*/**', '*.tmp']);
        $this->assertTrue($ex->matches('wp-content/cache'));
        $this->assertTrue($ex->matches('wp-content/cache/a/b.html'));
        $this->assertFalse($ex->matches('wp-content/cache-other/x'));
        $this->assertTrue($ex->matches('wp-content/plugins/x/.git/HEAD'));
        $this->assertTrue($ex->matches('wp-content/wpvividbackups/f.zip'));
        $this->assertTrue($ex->matches('a.tmp'));
        $this->assertFalse($ex->matches('dir/a.tmp'));
    }

    public function testDefaultsDoNotExcludeCommonPluginFolders(): void
    {
        $ex = new Excludes(Excludes::defaults());
        $this->assertFalse($ex->matches('wp-content/plugins/woocommerce/src/Internal/core'));
        $this->assertTrue($ex->matches('wp-content/updraft/backup.zip'));
    }

    public function testBracketNegation(): void
    {
        $ex = new Excludes(['[!a]*.tmp']);
        $this->assertTrue($ex->matches('b.tmp'));
        $this->assertFalse($ex->matches('a.tmp'));
    }

    /** @dataProvider spellings */
    public function testEverySpellingOfAFolderIsUnderstood(string $pattern): void
    {
        $ex = new Excludes([$pattern]);
        $this->assertTrue($ex->matches('wp-content/uploads/private'), 'the folder');
        $this->assertTrue($ex->matches('wp-content/uploads/private/a/b.pdf'), 'what is in it');
        $this->assertFalse($ex->matches('wp-content/uploads/private-not/b.pdf'));
        $this->assertFalse($ex->matches('wp-content/uploads'));
    }

    public static function spellings(): array
    {
        $out = [];
        foreach (['wp-content/uploads/private/**', '/wp-content/uploads/private/**', './wp-content/uploads/private/**', 'wp-content//uploads/private/**',
            'wp-content/./uploads/private/**', '.\\wp-content\\uploads\\private\\**', '././/wp-content/uploads/private/./**', ' wp-content/uploads/private/** '] as $p) {
            $out[$p] = [$p];
        }
        return $out;
    }

    public function testAWholeAddressOnTheServerCountsFromTheSite(): void
    {
        $this->assertSame('wp-content/x/**', Excludes::fromRoot('/var/www/html/wp-content/x/**', '/var/www/html/'));
        $this->assertSame('wp-content/x', Excludes::fromRoot('C:\\inetpub\\wwwroot\\wp-content\\x', 'C:\\inetpub\\wwwroot/'));
        $this->assertSame('/var/www/html-old/x', Excludes::fromRoot('/var/www/html-old/x', '/var/www/html/'));
        $this->assertSame('wp-content/x', Excludes::fromRoot('wp-content/x', '/'), 'a site in the root of the server');
        $this->assertSame('', Excludes::fromRoot('/var/www/html/', '/var/www/html/'));
    }

    public function testSpecialNamesStayWhatTheyAre(): void
    {
        foreach (['*.sql' => 'a.sql', '.htaccess' => '.htaccess', '..foo/**' => '..foo/x', '...' => '...', '**/.git/**' => 'a/.git/x'] as $pattern => $path) {
            $this->assertTrue((new Excludes([(string) $pattern]))->matches($path), (string) $pattern);
        }
        foreach (['.', './', '//', '/./'] as $nothing) {
            $this->assertFalse((new Excludes([$nothing]))->matches('index.php'), $nothing);
        }
        $this->assertFalse((new Excludes(['wp-content/../wp-config.php']))->matches('wp-config.php'));
    }

    public function testEmptyClassIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Excludes(['[]']);
    }
}
