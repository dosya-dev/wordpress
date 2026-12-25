<?php
namespace Dosya\Backup\Tests\integration\Support;

use Dosya\Backup\Db\Db;

/** Another Db with a look at every statement: $on may answer for the server (a one-element array) or return null to let it through. */
final class WatchedDb implements Db
{
    private Db $db;
    /** @var callable */
    private $on;

    public function __construct(Db $db, callable $on)
    {
        $this->db = $db;
        $this->on = $on;
    }

    public function exec(string $sql): int { return ($this->on)($sql)[0] ?? $this->db->exec($sql); }
    public function rows(string $sql): array { return ($this->on)($sql)[0] ?? $this->db->rows($sql); }
    public function value(string $sql)
    {
        $r = ($this->on)($sql);
        return $r === null ? $this->db->value($sql) : $r[0];
    }
    public function quote(?string $v): string { return $this->db->quote($v); }
    public function ident(string $name): string { return $this->db->ident($name); }
    public function prefix(): string { return $this->db->prefix(); }
    public function serverVersion(): string { return $this->db->serverVersion(); }
    public function charset(): string { return $this->db->charset(); }
    public function setCharset(string $charset): void { $this->db->setCharset($charset); }
}
