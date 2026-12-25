<?php
namespace Dosya\Backup\Tests\integration\Support;

use Dosya\Backup\Db\Db;
use Dosya\Backup\Db\MysqliConnection;

/** A connection the server closes in the middle of the work, as hosts with a short timeout do. */
final class BreakingDb extends MysqliConnection
{
    private ?Db $server = null;
    private int $left = 0;

    public static function open(string $prefix): self
    {
        return new self(new \mysqli((string) getenv('DOSYA_TEST_DB_HOST'), (string) getenv('DOSYA_TEST_DB_USER'),
            (string) getenv('DOSYA_TEST_DB_PASS'), (string) getenv('DOSYA_TEST_DB_NAME')), $prefix);
    }

    /** @param Db $server another connection, through which this one is closed once $statements more have run */
    public function breakAfter(int $statements, Db $server): void
    {
        $this->left = $statements;
        $this->server = $server;
    }

    public function exec(string $sql): int
    {
        $this->count();
        return parent::exec($sql);
    }

    public function rows(string $sql): array
    {
        $this->count();
        return parent::rows($sql);
    }

    private function count(): void
    {
        if ($this->server !== null && $this->left-- === 0) {
            $this->server->exec('KILL ' . $this->m->thread_id);
        }
    }
}
