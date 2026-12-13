<?php
namespace Dosya\Backup\Tests\unit\Wp;

use Dosya\Backup\Connect\Connection;
use Dosya\Backup\Wp\Plugin;
use PHPUnit\Framework\TestCase;

/**
 * base_url is stored unsealed next to the sealed site key, so production
 * ignores it: an edited option row must not send the key and backups to
 * another host (report ct_t2yf).
 */
final class ConnectionBaseTest extends TestCase
{
    public function testProductionIgnoresTheStoredBaseUrl(): void
    {
        $stored = Connection::fromArray(['base_url' => 'https://attacker.example', 'site_key' => 'dos_k'])->baseUrl;
        $this->assertSame('https://attacker.example', $stored);
        $this->assertSame('https://api.dosya.dev', Plugin::connectionBase($stored, false, 'https://api.dosya.dev'));
        $this->assertSame('https://pinned.example', Plugin::connectionBase($stored, false, 'https://pinned.example'));
    }

    public function testDebugKeepsTheStoredBaseUrl(): void
    {
        $this->assertSame('http://fake-dosya:8080', Plugin::connectionBase('http://fake-dosya:8080', true, 'https://api.dosya.dev'));
        $this->assertSame('https://api.dosya.dev', Plugin::connectionBase('', true, 'https://api.dosya.dev'));
    }
}
