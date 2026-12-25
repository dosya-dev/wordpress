<?php
namespace Dosya\Backup\Tests\unit\Db;

use Dosya\Backup\Db\Collation;
use PHPUnit\Framework\TestCase;

final class CollationTest extends TestCase
{
    public function testDowngradesUnsupportedCollations(): void
    {
        $ddl = 'CREATE TABLE `x` (`a` varchar(10) COLLATE utf8mb4_0900_ai_ci) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci';
        [$out, $subs] = Collation::rewrite($ddl, ['utf8mb4_unicode_ci', 'utf8mb4_general_ci', 'utf8_general_ci']);
        $this->assertStringNotContainsString('0900', $out);
        $this->assertStringContainsString('utf8mb4_unicode_ci', $out);
        $this->assertSame(['utf8mb4_0900_ai_ci' => 'utf8mb4_unicode_ci'], $subs);
    }

    public function testMapsUtf8mb3ForOlderServers(): void
    {
        [$out] = Collation::rewrite('DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci', ['utf8_unicode_ci', 'utf8_general_ci']);
        $this->assertSame('DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci', $out);
    }

    /** MariaDB lists a collation that several character sets share once, without a character set in front. */
    public function testKnowsTheCollationsThatAreListedWithoutACharacterSet(): void
    {
        $names = Collation::supported([['Collation' => 'utf8mb4_general_ci', 'Charset' => 'utf8mb4', 'Id' => '45'],
            ['Collation' => 'uca1400_ai_ci', 'Charset' => null, 'Id' => null], ['Collation' => 'uca1400_turkish_as_cs', 'Charset' => null, 'Id' => null]]);
        $ddl = 'CREATE TABLE `x` (`a` text CHARACTER SET utf8mb3 COLLATE utf8mb3_uca1400_turkish_as_cs, `b` text COLLATE utf8mb4_0900_ai_ci) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci';
        [$out, $subs] = Collation::rewrite($ddl, array_merge($names, ['utf8mb3_general_ci']));
        $this->assertSame(str_replace('utf8mb4_0900_ai_ci', 'utf8mb4_general_ci', $ddl), $out);
        $this->assertSame(['utf8mb4_0900_ai_ci' => 'utf8mb4_general_ci'], $subs);
    }

    public function testLeavesSupportedCollationsAlone(): void
    {
        [$out, $subs] = Collation::rewrite('COLLATE=utf8mb4_unicode_520_ci', ['utf8mb4_unicode_520_ci']);
        $this->assertSame('COLLATE=utf8mb4_unicode_520_ci', $out);
        $this->assertSame([], $subs);
    }
}
