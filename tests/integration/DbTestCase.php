<?php
namespace Dosya\Backup\Tests\integration;

use Dosya\Backup\Db\MysqliConnection;
use Dosya\Backup\Db\MysqliDb;
use PHPUnit\Framework\TestCase;

abstract class DbTestCase extends TestCase
{
    protected MysqliDb $db;
    protected string $prefix;
    /** @var MysqliDb[] */
    private array $connections = [];

    protected function setUp(): void
    {
        if (!getenv('DOSYA_TEST_DB_HOST')) {
            $this->markTestSkipped('DOSYA_TEST_DB_HOST not set; run through bin/test integration');
        }
        $this->prefix = 't' . bin2hex(random_bytes(3)) . '_';
        $this->db = $this->connect($this->prefix);
    }

    /**
     * Closed when the test is over. PHPUnit keeps every test object, and all it holds, until the end of the run, and a
     * server takes about 150 connections.
     */
    protected function connect(string $prefix, string $charset = 'utf8mb4'): MysqliDb
    {
        return $this->connections[] = new MysqliDb((string) getenv('DOSYA_TEST_DB_HOST'), (string) getenv('DOSYA_TEST_DB_USER'),
            (string) getenv('DOSYA_TEST_DB_PASS'), (string) getenv('DOSYA_TEST_DB_NAME'), $prefix, $charset);
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        foreach ($this->db->rows('SHOW FULL TABLES') as $row) {
            [$name, $type] = array_values($row);
            if (strpos($name, $this->prefix) === 0 || strpos($name, 'dosya_t_') === 0 || strpos($name, 'dosya_o_') === 0) {
                $this->db->exec(($type === 'VIEW' ? 'DROP VIEW ' : 'DROP TABLE ') . $this->db->ident($name));
            }
        }
        foreach ($this->connections as $db) {
            \Closure::bind(function (): void { $this->m->close(); }, $db, MysqliConnection::class)();
        }
    }
}
